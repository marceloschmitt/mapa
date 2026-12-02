#!/usr/bin/env python3
"""Episodios de alarme: quando cada alarme comecou, se resolveu e quantas acoes recebeu.

Um episodio e a sequencia de coletas completas em que o mesmo alarme (aluno,
curso, disciplina, tipo) aparece, dentro do semestre. Regras:

- sumiu por menos de DIAS_CONFIRMACAO (14) dias e voltou: o mesmo episodio
  (as acoes dos dois trechos se somam);
- ficou DIAS_CONFIRMACAO dias ou mais fora, com pelo menos MIN_AULAS_CONFIRMACAO
  (3) aulas com chamada lancada nesse periodo e o aluno ainda cursando:
  resolvido, com fim = dia em que sumiu;
- voltou depois de resolvido: novo episodio (recaida = 1) e o anterior fica
  com recaiu = 1.

Sem aulas lancadas no periodo (recesso, fim das aulas, chamada atrasada) o
episodio continua em observacao: o alarme pode ter sumido so porque nao houve
falta registrada. Outros desfechos: trancou (aluno trancou o curso ou a
disciplina), saiu (aluno ou disciplina fora da coleta), regra_mudou (a regra do
tipo foi desligada ou alterada entre a ultima coleta com o alarme e a primeira
sem) e fim_semestre (o semestre mudou com o episodio aberto).

Processa as coletas completas uma a uma, em ordem, a partir da ultima ja
processada (configuracoes: episodios_ultima_coleta). Na primeira rodada percorre
o semestre atual desde a primeira coleta. As acoes (contatos_aluno ligados ao
alarme em contato_alarmes, ou sem vinculo e da mesma disciplina) sao recontadas a
cada rodada para todos os episodios do semestre, porque contatos podem ser
registrados com data retroativa.

Roda no fim do pipeline (executar_coleta.py) e no inicio de gerar_efeito_contatos.py.

Uso:
    python3 gerar_episodios.py
    python3 gerar_episodios.py --refazer    # apaga os episodios do semestre atual e recalcula
"""

from __future__ import annotations

import argparse
import json
import sys
import time
from bisect import bisect_left, bisect_right
from collections import defaultdict
from dataclasses import dataclass
from datetime import date, timedelta
from typing import Any, Dict, Iterable, List, Optional, Set, Tuple

from config_alarmes import normalizar
from db import conectar, fechar

DIAS_CONFIRMACAO = 14
MIN_AULAS_CONFIRMACAO = 3
CHAVE_ULTIMA_COLETA = "episodios_ultima_coleta"
# Acao que nao e da equipe: o e-mail que o MAPA manda sozinho (e os reenvios).
CANAIS_AUTOMATICOS = frozenset({"email_automatico"})
COLETA_COMPLETA = "(status IS NULL OR status = 'completa')"
DESFECHOS = ("resolvido", "trancou", "saiu", "regra_mudou", "fim_semestre")
# Parametros que decidem se o alarme existe; os de severidade e de texto nao entram.
REGRAS_POR_TIPO: Dict[str, Tuple[str, ...]] = {
    "percentual_baixo": ("frequencia_ativo", "frequencia_limite", "frequencia_carencia_semanas"),
    "faltas_4dias": ("faltas_dias_ativo", "faltas_dias_minimo", "faltas_dias_janela"),
    "faltas_3semanas": ("faltas_semanas_ativo", "faltas_semanas_total", "faltas_semanas_janela_dias"),
}
LOTE = 500

Chave = Tuple[int, int, str, str]  # aluno_id, curso_id, codigo_disciplina ('' = alarme do curso), tipo
Semestre = Tuple[str, str]  # coletas.data_inicial, coletas.data_final


@dataclass
class Coleta:
    """Uma coleta completa: dia (de executada_em), momento exato e semestre."""

    id: int
    dia: date
    momento: str
    semestre: Semestre


@dataclass
class Presenca:
    """Um alarme presente numa coleta."""

    severidade: str = "alto"
    disciplina: Optional[str] = None
    id_turma: Optional[int] = None


@dataclass
class Situacao:
    """Como esta o aluno na coleta em que o episodio em observacao e avaliado."""

    trancou: bool = False
    no_curso: bool = True
    cursando: bool = True
    aulas: int = 0
    regra_mudou: bool = False


@dataclass
class Episodio:
    """Uma linha de alarme_episodios."""

    chave: Chave
    semestre: Semestre
    numero: int
    inicio: date
    coleta_inicio: int
    ultima_presenca: date
    coleta_ultima: int
    severidade_max: str = "alto"
    primeiro_critico: Optional[date] = None
    disciplina: Optional[str] = None
    id_turma: Optional[int] = None
    status: str = "ativo"
    ausente_desde: Optional[date] = None
    coleta_ausente: Optional[int] = None
    desfecho: Optional[str] = None
    fim: Optional[date] = None
    recaida: bool = False
    recaiu: bool = False
    recaiu_em: Optional[date] = None
    aulas_ausente: int = 0
    id: Optional[int] = None
    alterado: bool = True


def decidir_fechamento(episodio: Episodio, situacao: Situacao, dia: date) -> Optional[str]:
    """Desfecho do episodio em observacao na coleta do dia, ou None para continuar observando.

    So decide depois de DIAS_CONFIRMACAO dias fora: antes disso o alarme ainda
    pode voltar e ser o mesmo episodio. Sem aulas lancadas no periodo, continua
    em observacao (o alarme pode ter sumido so por falta de chamada).
    """
    if episodio.ausente_desde is None or (dia - episodio.ausente_desde).days < DIAS_CONFIRMACAO:
        return None
    if situacao.trancou:
        return "trancou"
    if situacao.regra_mudou:
        return "regra_mudou"
    if not situacao.no_curso or not situacao.cursando:
        return "saiu"
    if situacao.aulas < MIN_AULAS_CONFIRMACAO:
        return None
    return "resolvido"


class Estado:
    """Episodios de um semestre em memoria: os abertos e o ultimo encerrado de cada chave."""

    def __init__(self, semestre: Semestre, episodios: Iterable[Episodio] = ()) -> None:
        self.semestre = semestre
        self.abertos: Dict[Chave, Episodio] = {}
        self.ultimo_encerrado: Dict[Chave, Episodio] = {}
        self.todos: List[Episodio] = []
        for episodio in episodios:
            self.todos.append(episodio)
            if episodio.status == "encerrado":
                self._lembrar_encerrado(episodio)
            else:
                self.abertos[episodio.chave] = episodio

    def _lembrar_encerrado(self, episodio: Episodio) -> None:
        atual = self.ultimo_encerrado.get(episodio.chave)
        if atual is None or episodio.numero > atual.numero:
            self.ultimo_encerrado[episodio.chave] = episodio

    def aplicar_presencas(self, coleta: Coleta, presentes: Dict[Chave, Presenca]) -> List[Episodio]:
        """Atualiza os episodios com os alarmes da coleta; devolve os que estao em observacao."""
        for chave, presenca in presentes.items():
            episodio = self.abertos.get(chave)
            if episodio is None:
                anterior = self.ultimo_encerrado.get(chave)
                episodio = Episodio(
                    chave=chave,
                    semestre=self.semestre,
                    numero=anterior.numero + 1 if anterior else 1,
                    inicio=coleta.dia,
                    coleta_inicio=coleta.id,
                    ultima_presenca=coleta.dia,
                    coleta_ultima=coleta.id,
                )
                if anterior is not None and anterior.desfecho == "resolvido":
                    episodio.recaida = True
                    anterior.recaiu = True
                    anterior.recaiu_em = coleta.dia
                    anterior.alterado = True
                self.abertos[chave] = episodio
                self.todos.append(episodio)
            elif episodio.status == "observacao":
                # Voltou antes de confirmar: o mesmo episodio.
                episodio.status = "ativo"
                episodio.ausente_desde = None
                episodio.coleta_ausente = None
                episodio.aulas_ausente = 0
            episodio.ultima_presenca = coleta.dia
            episodio.coleta_ultima = coleta.id
            if presenca.severidade == "critico":
                episodio.severidade_max = "critico"
                if episodio.primeiro_critico is None:
                    episodio.primeiro_critico = coleta.dia
            if presenca.disciplina:
                episodio.disciplina = presenca.disciplina
            if presenca.id_turma:
                episodio.id_turma = presenca.id_turma
            episodio.alterado = True

        observando: List[Episodio] = []
        for chave, episodio in self.abertos.items():
            if chave in presentes:
                continue
            if episodio.status == "ativo":
                episodio.status = "observacao"
                episodio.ausente_desde = coleta.dia
                episodio.coleta_ausente = coleta.id
                episodio.alterado = True
            observando.append(episodio)
        return observando

    def encerrar(self, episodio: Episodio, desfecho: str) -> None:
        """Fecha o episodio; fim = dia em que sumiu (ou a ultima presenca, se nunca sumiu)."""
        episodio.status = "encerrado"
        episodio.desfecho = desfecho
        episodio.fim = episodio.ausente_desde or episodio.ultima_presenca
        episodio.alterado = True
        self.abertos.pop(episodio.chave, None)
        self._lembrar_encerrado(episodio)

    def encerrar_semestre(self) -> None:
        """O semestre mudou: o que ficou aberto ou em observacao fecha sem conclusao."""
        for episodio in list(self.abertos.values()):
            self.encerrar(episodio, "fim_semestre")


def _data(texto: Any) -> Optional[date]:
    """Data (AAAA-MM-DD) de um texto do banco."""
    valor = str(texto or "").strip()[:10]
    try:
        return date.fromisoformat(valor)
    except ValueError:
        return None


def _iso(dia: Optional[date]) -> Optional[str]:
    return dia.isoformat() if dia else None


def _lotes(valores: List[int]) -> Iterable[List[int]]:
    for i in range(0, len(valores), LOTE):
        yield valores[i:i + LOTE]


def coletas_completas(conn: Any) -> List[Coleta]:
    """Coletas completas (ou antigas sem status), em ordem."""
    coletas: List[Coleta] = []
    for row in conn.execute(
        f"""
        SELECT id, executada_em, COALESCE(data_inicial, ''), COALESCE(data_final, '')
        FROM coletas
        WHERE {COLETA_COMPLETA}
        ORDER BY id
        """
    ).fetchall():
        dia = _data(row[1])
        if dia is not None:
            coletas.append(Coleta(int(row[0]), dia, str(row[1]), (str(row[2]), str(row[3]))))
    return coletas


def presencas_da_coleta(conn: Any, coleta_id: int) -> Dict[Chave, Presenca]:
    """Alarmes da coleta por chave."""
    return {
        (int(r[0]), int(r[1]), str(r[2] or ""), str(r[3])): Presenca(
            str(r[4] or "alto"),
            str(r[5]) if r[5] else None,
            int(r[6]) if r[6] is not None else None,
        )
        for r in conn.execute(
            """
            SELECT aluno_id, curso_id, codigo_disciplina, tipo, severidade, disciplina, id_turma
            FROM alarmes
            WHERE coleta_id = ?
            """,
            (coleta_id,),
        ).fetchall()
    }


COLUNAS = (
    "id, semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, disciplina, tipo, "
    "id_turma, numero, inicio, coleta_inicio, ultima_presenca, coleta_ultima, severidade_max, "
    "primeiro_critico, status, ausente_desde, coleta_ausente, desfecho, fim, recaida, recaiu, "
    "recaiu_em, aulas_ausente"
)


def carregar_episodios(conn: Any, semestre: Semestre) -> List[Episodio]:
    """Episodios do semestre gravados no banco."""
    episodios: List[Episodio] = []
    for r in conn.execute(
        f"SELECT {COLUNAS} FROM alarme_episodios WHERE semestre_inicio = ? AND semestre_fim = ? ORDER BY id",
        semestre,
    ).fetchall():
        episodios.append(Episodio(
            id=int(r[0]),
            semestre=(str(r[1]), str(r[2])),
            chave=(int(r[3]), int(r[4]), str(r[5] or ""), str(r[7])),
            disciplina=str(r[6]) if r[6] else None,
            id_turma=int(r[8]) if r[8] is not None else None,
            numero=int(r[9]),
            inicio=_data(r[10]) or date.min,
            coleta_inicio=int(r[11]),
            ultima_presenca=_data(r[12]) or date.min,
            coleta_ultima=int(r[13]),
            severidade_max=str(r[14] or "alto"),
            primeiro_critico=_data(r[15]),
            status=str(r[16]),
            ausente_desde=_data(r[17]),
            coleta_ausente=int(r[18]) if r[18] is not None else None,
            desfecho=str(r[19]) if r[19] else None,
            fim=_data(r[20]),
            recaida=bool(r[21]),
            recaiu=bool(r[22]),
            recaiu_em=_data(r[23]),
            aulas_ausente=int(r[24] or 0),
            alterado=False,
        ))
    return episodios


def gravar_episodios(conn: Any, episodios: Iterable[Episodio]) -> int:
    """Insere os novos e atualiza os alterados; devolve quantos foram gravados."""
    gravados = 0
    atualizacoes = []
    for e in episodios:
        if not e.alterado:
            continue
        valores = (
            e.disciplina, e.id_turma, e.inicio.isoformat(), e.coleta_inicio,
            e.ultima_presenca.isoformat(), e.coleta_ultima, e.severidade_max, _iso(e.primeiro_critico),
            e.status, _iso(e.ausente_desde), e.coleta_ausente, e.desfecho, _iso(e.fim),
            int(e.recaida), int(e.recaiu), _iso(e.recaiu_em), e.aulas_ausente,
        )
        if e.id is None:
            cursor = conn.execute(
                """
                INSERT INTO alarme_episodios (
                    semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, tipo, numero,
                    disciplina, id_turma, inicio, coleta_inicio, ultima_presenca, coleta_ultima,
                    severidade_max, primeiro_critico, status, ausente_desde, coleta_ausente, desfecho,
                    fim, recaida, recaiu, recaiu_em, aulas_ausente
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                """,
                (e.semestre[0], e.semestre[1], e.chave[0], e.chave[1], e.chave[2], e.chave[3], e.numero)
                + valores,
            )
            e.id = int(cursor.lastrowid)
        else:
            atualizacoes.append(valores + (e.id,))
        e.alterado = False
        gravados += 1
    if atualizacoes:
        conn.executemany(
            """
            UPDATE alarme_episodios
            SET disciplina = ?, id_turma = ?, inicio = ?, coleta_inicio = ?, ultima_presenca = ?,
                coleta_ultima = ?, severidade_max = ?, primeiro_critico = ?, status = ?,
                ausente_desde = ?, coleta_ausente = ?, desfecho = ?, fim = ?, recaida = ?, recaiu = ?,
                recaiu_em = ?, aulas_ausente = ?, atualizado_em = datetime('now', 'localtime')
            WHERE id = ?
            """,
            atualizacoes,
        )
    return gravados


class Contexto:
    """O que a avaliacao dos episodios em observacao le do banco, carregado uma vez por semestre."""

    def __init__(self, conn: Any, semestre: Semestre, coletas: Dict[int, Coleta]) -> None:
        self.conn = conn
        self.coletas = coletas
        inicio = semestre[0] or "0000-00-00"

        self.aulas_turma: Dict[int, List[date]] = defaultdict(list)
        for r in conn.execute(
            "SELECT id_turma, data_aula FROM turma_aulas WHERE data_aula >= ? ORDER BY id_turma, data_aula",
            (inicio,),
        ).fetchall():
            dia = _data(r[1])
            if dia is not None:
                self.aulas_turma[int(r[0])].append(dia)

        self.aulas_disciplina: Dict[Tuple[str, int], List[date]] = defaultdict(list)
        for r in conn.execute(
            """
            SELECT codigo_disciplina, curso_id, data_aula FROM disciplina_aulas
            WHERE data_aula >= ? AND curso_id IS NOT NULL
            ORDER BY codigo_disciplina, curso_id, data_aula
            """,
            (inicio,),
        ).fetchall():
            dia = _data(r[2])
            if dia is not None:
                self.aulas_disciplina[(str(r[0]), int(r[1]))].append(dia)

        # Configuracao em vigor por momento: a primeira gravacao vale tambem para antes dela.
        self.configs: List[Tuple[str, Dict[str, Any]]] = []
        for r in conn.execute(
            "SELECT salvo_em, config_json FROM alarme_config_historico ORDER BY salvo_em, id"
        ).fetchall():
            try:
                config = normalizar(json.loads(str(r[1] or "{}")))
            except (TypeError, ValueError):
                continue
            self.configs.append((str(r[0]), config))

    def config_em(self, momento: str) -> Optional[Dict[str, Any]]:
        if not self.configs:
            return None
        vigente = self.configs[0][1]
        for salvo_em, config in self.configs:
            if salvo_em <= momento:
                vigente = config
            else:
                break
        return vigente

    def regra_mudou(self, episodio: Episodio) -> bool:
        """A regra do tipo mudou entre a ultima coleta com o alarme e a primeira sem?"""
        antes = self.coletas.get(episodio.coleta_ultima)
        depois = self.coletas.get(episodio.coleta_ausente or -1)
        if antes is None or depois is None or not self.configs:
            return False
        config_antes = self.config_em(antes.momento)
        config_depois = self.config_em(depois.momento)
        if config_antes is None or config_depois is None:
            return False
        return any(
            config_antes.get(campo) != config_depois.get(campo)
            for campo in REGRAS_POR_TIPO.get(episodio.chave[3], ())
        )

    def _datas_com_chamada(
        self,
        codigo: str,
        curso_id: int,
        id_turma: Optional[int],
        ultima_turma: Dict[int, date],
        ultima_disciplina: Dict[Tuple[str, int], date],
        inicio: date,
        fim: date,
    ) -> Set[date]:
        """Dias de aula da turma (ou da grade da disciplina) ate a ultima chamada lancada."""
        datas: List[date] = []
        limite: Optional[date] = None
        if id_turma is not None and self.aulas_turma.get(id_turma) and id_turma in ultima_turma:
            datas, limite = self.aulas_turma[id_turma], ultima_turma[id_turma]
        elif self.aulas_disciplina.get((codigo, curso_id)) and (codigo, curso_id) in ultima_disciplina:
            datas, limite = self.aulas_disciplina[(codigo, curso_id)], ultima_disciplina[(codigo, curso_id)]
        if not datas or limite is None:
            return set()
        ate = min(fim, limite)
        if ate < inicio:
            return set()
        return set(datas[bisect_left(datas, inicio):bisect_right(datas, ate)])

    def situacoes(
        self,
        coleta: Coleta,
        episodios: List[Episodio],
        ate: Optional[date] = None,
    ) -> List[Situacao]:
        """Situacao do aluno, na coleta, de cada episodio informado (na mesma ordem).

        Aulas = dias com chamada lancada de ausente_desde ate `ate` (padrao: o dia da coleta).
        """
        if not episodios:
            return []
        fim = ate or coleta.dia
        alunos = sorted({e.chave[0] for e in episodios})
        trancados: Set[Tuple[int, int]] = set()
        no_curso: Set[Tuple[int, int]] = set()
        disciplinas: Dict[Tuple[int, int], Dict[str, Tuple[str, Optional[int]]]] = defaultdict(dict)
        for lote in _lotes(alunos):
            marcas = ", ".join("?" for _ in lote)
            for r in self.conn.execute(
                f"SELECT aluno_id, curso_id FROM alunos_trancados WHERE coleta_id = ? AND aluno_id IN ({marcas})",
                [coleta.id, *lote],
            ).fetchall():
                trancados.add((int(r[0]), int(r[1])))
            for r in self.conn.execute(
                f"SELECT aluno_id, curso_id FROM frequencia_curso WHERE coleta_id = ? AND aluno_id IN ({marcas})",
                [coleta.id, *lote],
            ).fetchall():
                no_curso.add((int(r[0]), int(r[1])))
            for r in self.conn.execute(
                f"""
                SELECT aluno_id, curso_id, codigo_disciplina, COALESCE(TRIM(situacao), ''), id_turma
                FROM frequencia_disciplina
                WHERE coleta_id = ? AND aluno_id IN ({marcas})
                """,
                [coleta.id, *lote],
            ).fetchall():
                disciplinas[(int(r[0]), int(r[1]))][str(r[2])] = (
                    str(r[3]), int(r[4]) if r[4] is not None else None
                )

        ultima_turma: Dict[int, date] = {}
        for r in self.conn.execute(
            """
            SELECT id_turma, MAX(data_ultima_aula) FROM turma_ultima_aula
            WHERE coleta_id = ? AND data_ultima_aula IS NOT NULL AND TRIM(data_ultima_aula) <> ''
            GROUP BY id_turma
            """,
            (coleta.id,),
        ).fetchall():
            dia = _data(r[1])
            if dia is not None:
                ultima_turma[int(r[0])] = dia
        ultima_disciplina: Dict[Tuple[str, int], date] = {}
        for r in self.conn.execute(
            """
            SELECT codigo_disciplina, curso_id, data_ultima_aula FROM disciplina_ultima_aula
            WHERE coleta_id = ? AND data_ultima_aula IS NOT NULL AND TRIM(data_ultima_aula) <> ''
            """,
            (coleta.id,),
        ).fetchall():
            dia = _data(r[2])
            if dia is not None:
                ultima_disciplina[(str(r[0]), int(r[1]))] = dia

        saida: List[Situacao] = []
        for episodio in episodios:
            aluno_id, curso_id, codigo, _ = episodio.chave
            par = (aluno_id, curso_id)
            do_aluno = disciplinas.get(par, {})
            situacao = Situacao(
                trancou=par in trancados,
                no_curso=par in no_curso,
                regra_mudou=self.regra_mudou(episodio),
            )
            inicio = episodio.ausente_desde or coleta.dia
            if codigo:
                registro = do_aluno.get(codigo)
                if registro is None:
                    situacao.cursando = False
                elif registro[0]:
                    # Disciplina trancada ou cancelada.
                    situacao.trancou = True
                else:
                    datas = self._datas_com_chamada(
                        codigo, curso_id, registro[1] or episodio.id_turma,
                        ultima_turma, ultima_disciplina, inicio, fim,
                    )
                    situacao.aulas = len(datas)
            else:
                # Alarme do curso: aulas de qualquer disciplina ativa do aluno.
                datas = set()
                for cod, (situacao_disc, id_turma) in do_aluno.items():
                    if situacao_disc:
                        continue
                    datas |= self._datas_com_chamada(
                        cod, curso_id, id_turma, ultima_turma, ultima_disciplina, inicio, fim
                    )
                situacao.aulas = len(datas)
            saida.append(situacao)
        return saida


def _ler_ultima_processada(conn: Any) -> Optional[int]:
    row = conn.execute("SELECT valor FROM configuracoes WHERE chave = ?", (CHAVE_ULTIMA_COLETA,)).fetchone()
    if row is None:
        return None
    try:
        return int(str(row[0]).strip())
    except ValueError:
        return None


def _gravar_ultima_processada(conn: Any, coleta_id: int) -> None:
    conn.execute(
        """
        INSERT INTO configuracoes (chave, valor, descricao, atualizado_em)
        VALUES (?, ?, 'Ultima coleta processada em alarme_episodios', datetime('now', 'localtime'))
        ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor, atualizado_em = excluded.atualizado_em
        """,
        (CHAVE_ULTIMA_COLETA, str(coleta_id)),
    )


def _encerrar_outros_semestres(conn: Any, semestre: Semestre) -> int:
    cursor = conn.execute(
        """
        UPDATE alarme_episodios
        SET status = 'encerrado', desfecho = 'fim_semestre',
            fim = COALESCE(ausente_desde, ultima_presenca), atualizado_em = datetime('now', 'localtime')
        WHERE status <> 'encerrado' AND NOT (semestre_inicio = ? AND semestre_fim = ?)
        """,
        semestre,
    )
    return int(cursor.rowcount or 0)


def recontar_acoes(conn: Any, semestre: Semestre) -> int:
    """Conta as acoes de cada episodio do semestre; devolve quantos mudaram.

    Acao do episodio = contato do aluno/curso entre o inicio e o dia em que o
    alarme sumiu (ou ate hoje), ligado ao alarme pela chave em contato_alarmes;
    contato sem nenhum vinculo com chave (registrado sem alarme na coleta, ou
    de antes de existir o vinculo) conta para os episodios da mesma disciplina,
    ou para todos se nao tiver disciplina.
    """
    episodios = conn.execute(
        """
        SELECT id, aluno_id, curso_id, codigo_disciplina, tipo, inicio, ausente_desde, fim,
               acoes_auto, acoes_equipe, primeira_acao, primeira_acao_equipe
        FROM alarme_episodios
        WHERE semestre_inicio = ? AND semestre_fim = ?
        """,
        semestre,
    ).fetchall()
    if not episodios:
        return 0
    inicio_semestre = semestre[0] or "0000-00-00"

    contatos: Dict[int, Tuple[int, int, date, str, str]] = {}
    for r in conn.execute(
        """
        SELECT id, aluno_id, curso_id, data_contato, canal, COALESCE(TRIM(codigo_disciplina), '')
        FROM contatos_aluno
        WHERE data_contato >= ?
        """,
        (inicio_semestre,),
    ).fetchall():
        dia = _data(r[3])
        if dia is not None:
            contatos[int(r[0])] = (int(r[1]), int(r[2]), dia, str(r[4] or ""), str(r[5]))

    por_chave: Dict[Chave, List[Tuple[date, str, int]]] = defaultdict(list)
    com_chave: Set[int] = set()
    for r in conn.execute(
        """
        SELECT ca.contato_id, ca.aluno_id, ca.curso_id, COALESCE(ca.codigo_disciplina, ''), ca.tipo
        FROM contato_alarmes ca
        JOIN contatos_aluno c ON c.id = ca.contato_id
        WHERE c.data_contato >= ? AND ca.tipo IS NOT NULL AND ca.aluno_id IS NOT NULL
        """,
        (inicio_semestre,),
    ).fetchall():
        contato_id = int(r[0])
        contato = contatos.get(contato_id)
        if contato is None:
            continue
        por_chave[(int(r[1]), int(r[2]), str(r[3]), str(r[4]))].append((contato[2], contato[3], contato_id))
        com_chave.add(contato_id)

    sem_vinculo: Dict[Tuple[int, int], List[Tuple[date, str, int, str]]] = defaultdict(list)
    for contato_id, (aluno_id, curso_id, dia, canal, codigo) in contatos.items():
        if contato_id not in com_chave:
            sem_vinculo[(aluno_id, curso_id)].append((dia, canal, contato_id, codigo))

    atualizacoes = []
    for r in episodios:
        chave: Chave = (int(r[1]), int(r[2]), str(r[3] or ""), str(r[4]))
        inicio = _data(r[5]) or date.min
        limite = _data(r[6]) or _data(r[7]) or date.max
        acoes: Dict[int, Tuple[date, str]] = {}
        for dia, canal, contato_id in por_chave.get(chave, ()):
            if inicio <= dia <= limite:
                acoes[contato_id] = (dia, canal)
        for dia, canal, contato_id, codigo in sem_vinculo.get((chave[0], chave[1]), ()):
            if inicio <= dia <= limite and (codigo == "" or chave[2] == "" or codigo == chave[2]):
                acoes[contato_id] = (dia, canal)
        automaticas = sum(1 for _, canal in acoes.values() if canal in CANAIS_AUTOMATICOS)
        equipe = [dia for dia, canal in acoes.values() if canal not in CANAIS_AUTOMATICOS]
        primeira = min((dia for dia, _ in acoes.values()), default=None)
        novo = (automaticas, len(equipe), _iso(primeira), _iso(min(equipe, default=None)))
        atual = (int(r[8] or 0), int(r[9] or 0), r[10], r[11])
        if novo != atual:
            atualizacoes.append(novo + (int(r[0]),))
    if atualizacoes:
        conn.executemany(
            """
            UPDATE alarme_episodios
            SET acoes_auto = ?, acoes_equipe = ?, primeira_acao = ?, primeira_acao_equipe = ?
            WHERE id = ?
            """,
            atualizacoes,
        )
    return len(atualizacoes)


def processar_coletas(conn: Any, pendentes: List[Coleta], todas: List[Coleta]) -> Dict[str, int]:
    """Aplica as coletas pendentes, em ordem, aos episodios gravados."""
    por_id = {c.id: c for c in todas}
    resumo = {"coletas": 0, "novos": 0, "encerrados": 0}
    estado: Optional[Estado] = None
    contexto: Optional[Contexto] = None
    for coleta in pendentes:
        if estado is None or coleta.semestre != estado.semestre:
            if estado is not None:
                estado.encerrar_semestre()
                gravar_episodios(conn, estado.todos)
            _encerrar_outros_semestres(conn, coleta.semestre)
            estado = Estado(coleta.semestre, carregar_episodios(conn, coleta.semestre))
            contexto = Contexto(conn, coleta.semestre, por_id)
        assert contexto is not None
        presentes = presencas_da_coleta(conn, coleta.id)
        # Voltou depois de 14 dias ou mais fora sem coleta no meio que confirmasse (coletas
        # esparsas, pipeline parado): o intervalo decide, ate a vespera da volta. Resolvido
        # ali, a volta vira um novo episodio (recaida); sem aulas no intervalo, e o mesmo.
        voltando = [
            e for chave, e in estado.abertos.items()
            if chave in presentes and e.status == "observacao" and e.ausente_desde is not None
            and (coleta.dia - e.ausente_desde).days >= DIAS_CONFIRMACAO
        ]
        vespera = coleta.dia - timedelta(days=1)
        for episodio, situacao in zip(voltando, contexto.situacoes(coleta, voltando, ate=vespera)):
            desfecho = decidir_fechamento(episodio, situacao, coleta.dia)
            if desfecho is not None:
                episodio.aulas_ausente = situacao.aulas
                estado.encerrar(episodio, desfecho)
                resumo["encerrados"] += 1
        antes = len(estado.todos)
        observando = estado.aplicar_presencas(coleta, presentes)
        resumo["novos"] += len(estado.todos) - antes
        prontos = [
            e for e in observando
            if e.ausente_desde is not None and (coleta.dia - e.ausente_desde).days >= DIAS_CONFIRMACAO
        ]
        for episodio, situacao in zip(prontos, contexto.situacoes(coleta, prontos)):
            episodio.aulas_ausente = situacao.aulas
            episodio.alterado = True
            desfecho = decidir_fechamento(episodio, situacao, coleta.dia)
            if desfecho is not None:
                estado.encerrar(episodio, desfecho)
                resumo["encerrados"] += 1
        resumo["coletas"] += 1
    if estado is not None:
        gravar_episodios(conn, estado.todos)
    return resumo


def atualizar_episodios(conn: Any, refazer: bool = False) -> Dict[str, Any]:
    """Processa as coletas completas ainda nao vistas e reconta as acoes do semestre atual.

    Numa transacao propria (BEGIN IMMEDIATE): o pipeline e o botao do portal
    podem rodar juntos sem processar a mesma coleta duas vezes.
    """
    if conn.in_transaction:
        conn.commit()
    conn.execute("BEGIN IMMEDIATE")
    try:
        todas = coletas_completas(conn)
        if not todas:
            conn.commit()
            return {"coletas": 0, "novos": 0, "encerrados": 0, "acoes": 0, "semestre": None}
        semestre = todas[-1].semestre
        ultima = _ler_ultima_processada(conn)
        if refazer or ultima is None:
            # Sem marca de progresso, refaz o semestre atual: nunca duplica episodios.
            conn.execute(
                "DELETE FROM alarme_episodios WHERE semestre_inicio = ? AND semestre_fim = ?", semestre
            )
            primeira = next(c for c in todas if c.semestre == semestre)
            ultima = primeira.id - 1
        pendentes = [c for c in todas if c.id > ultima]
        resumo: Dict[str, Any] = processar_coletas(conn, pendentes, todas)
        if pendentes:
            _gravar_ultima_processada(conn, pendentes[-1].id)
        resumo["acoes"] = recontar_acoes(conn, semestre)
        resumo["semestre"] = semestre
        conn.commit()
        return resumo
    except BaseException:
        conn.rollback()
        raise


def imprimir_resumo(conn: Any, resumo: Dict[str, Any], segundos: float) -> None:
    semestre = resumo.get("semestre")
    print("Episodios de alarme")
    if semestre is None:
        print("Nenhuma coleta completa.")
        return
    print(f"Semestre {semestre[0]} a {semestre[1]}: {resumo['coletas']} coleta(s) processada(s), "
          f"{resumo['novos']} episodio(s) novo(s), {resumo['encerrados']} encerrado(s), "
          f"acoes recontadas em {resumo['acoes']}.")
    linhas = conn.execute(
        """
        SELECT status, COALESCE(desfecho, ''), COUNT(*), SUM(recaiu)
        FROM alarme_episodios
        WHERE semestre_inicio = ? AND semestre_fim = ?
        GROUP BY 1, 2
        ORDER BY 1, 2
        """,
        semestre,
    ).fetchall()
    for status, desfecho, total, recaiu in linhas:
        rotulo = f"{status} ({desfecho})" if desfecho else status
        extra = f", {int(recaiu or 0)} recairam" if desfecho == "resolvido" else ""
        print(f"  {rotulo:<26} {int(total):>6}{extra}")
    print(f"Concluido em {segundos:.0f}s.")


def main(argv: Optional[List[str]] = None) -> int:
    """Ponto de entrada."""
    parser = argparse.ArgumentParser(description="Episodios de alarme (resolucao, recaida e acoes).")
    parser.add_argument(
        "--refazer",
        action="store_true",
        help="Apaga os episodios do semestre atual e recalcula desde a primeira coleta dele.",
    )
    args = parser.parse_args(argv)
    inicio = time.monotonic()
    conn = conectar()
    try:
        resumo = atualizar_episodios(conn, refazer=args.refazer)
        imprimir_resumo(conn, resumo, time.monotonic() - inicio)
    except Exception as erro:  # noqa: BLE001
        print(f"Erro ao gerar episodios: {erro}", file=sys.stderr)
        return 1
    finally:
        fechar()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
