#!/usr/bin/env python3
"""Acompanhamento dos alunos em risco e efeito dos contatos (manual).

So alunos/curso do semestre atual. Antes de tudo atualiza os episodios de
alarme (gerar_episodios.py). Grava:

1. Indicadores por aluno (acompanhamento_alunos), para as telas de eficacia e
   de resultados. "Em risco" e o primeiro alarme critico real (tabela alarmes,
   os mesmos da tela Alarmes). Para cada aluno em risco ou contatado: tipo e
   semana do risco, presenca nas 2 semanas antes e depois (retorno: voltou,
   parcial, nao_voltou, sem_aulas), trajetoria nas semanas 1-2 e 3-4
   (voltou_manteve, voltou_recaiu, nao_voltou, sem_aulas), contatos
   (contatos_aluno: primeiro, ultimo, dias do risco ao contato), retorno nas 2
   semanas apos o primeiro contato e presenca desde o ultimo contato.
   Ingressante, auxilio estudantil e nivel do curso entram como recortes.

2. A mesma trajetoria por disciplina (acompanhamento_disciplinas), a partir do
   primeiro alarme critico de cada disciplina nos episodios, e os alunos por
   curso e por disciplina (acompanhamento_totais).

3. Serie semanal (efeito_contatos_series/semanas) da tela de eficacia: faltas
   semana a semana em torno do 1o e do 2o contato da equipe e da comparacao.

As aulas vem da turma do aluno (turma_aulas), limitadas a ultima chamada
registrada da turma (turma_ultima_aula): dias sem chamada lancada nao contam,
senao pareceriam presenca e a taxa "depois" ficaria artificialmente baixa.
Sem turma identificada (ou sem dados dela), usa a grade e a ultima chamada
da disciplina no curso (disciplina_aulas, disciplina_ultima_aula). Quem saiu
do curso no meio do semestre continua na analise com os dados que havia.

Nao faz parte da coleta: le so o banco e pode levar alguns minutos.

Uso:
    python3 gerar_efeito_contatos.py
    python3 gerar_efeito_contatos.py --semanas 3 --min-aulas 4
"""

from __future__ import annotations

import argparse
import sys
import time
from bisect import bisect_right
from collections import Counter, defaultdict
from datetime import date, timedelta
from statistics import mean, median
from typing import Any, NamedTuple

from api_auth import carregar_config_api
from db import conectar, fechar
from gerar_episodios import atualizar_episodios
from risco_referencia import (
    SEMANAS_RETORNO,
    TIPOS,
    Disciplina,
    presenca,
    primeiro_critico,
    retorno_apos,
    semana_do_semestre,
    simular_alarmes,
    trajetoria_apos,
)

CANAL_NAO_INFORMADO = "nao_informado"
# Contato que nao e da equipe: o e-mail que o MAPA manda sozinho.
CANAIS_AUTOMATICOS = {"email_automatico"}
REFERENCIAS = ("primeiro", "segundo")
GRUPOS = ("contatado", "comparacao")
# Semanas gravadas antes da referencia (a tela mostra a tendencia anterior).
SEMANAS_ANTES = 6
# Coletas que o portal mostra: completas, ou antigas/manuais sem status.
COLETA_COMPLETA = "(status IS NULL OR status = 'completa')"

Par = tuple[int, int]

# Num mesmo dia com varios alarmes criticos, o tipo que vale (o de maior risco de evasao).
PRIORIDADE_TIPO = ("faltas_4dias", "faltas_3semanas", "percentual_baixo")
# Dias de aula minimos por janela de 2 semanas na trajetoria de uma disciplina so.
MIN_AULAS_DISCIPLINA = 2


class AlarmeCritico(NamedTuple):
    """Primeiro alarme critico do aluno/curso no semestre (tabela alarmes do portal)."""

    data: date
    tipo: str


def data_local(texto: Any) -> date | None:
    """Data (AAAA-MM-DD) de um datetime gravado no banco."""
    valor = str(texto or "").strip()
    try:
        return date.fromisoformat(valor[:10])
    except ValueError:
        return None


def semestre_atual(cursor: Any) -> dict[str, Any] | None:
    """Coletas do semestre da ultima coleta e a data de corte de cada uma."""
    ultima = cursor.execute(
        f"""
        SELECT id, data_inicial, data_final
        FROM coletas
        WHERE {COLETA_COMPLETA}
        ORDER BY id DESC
        LIMIT 1
        """
    ).fetchone()
    if ultima is None:
        return None

    primeira = cursor.execute(
        "SELECT MIN(id) FROM coletas WHERE data_final = ?",
        (ultima["data_final"],),
    ).fetchone()[0]
    primeira = int(primeira) if primeira is not None else int(ultima["id"])

    cortes: dict[int, date] = {}
    for row in cursor.execute(
        f"SELECT id, executada_em, data_referencia FROM coletas WHERE id >= ? AND {COLETA_COMPLETA}",
        (primeira,),
    ):
        referencia = data_local(row["data_referencia"])
        if referencia is None:
            executada = data_local(row["executada_em"])
            if executada is None:
                continue
            referencia = executada - timedelta(days=1)
        cortes[int(row["id"])] = referencia

    inicio = data_local(ultima["data_inicial"])
    if inicio is None:
        inicio = min(cortes.values()) if cortes else date.today()

    return {
        "ultima_id": int(ultima["id"]),
        "primeira_id": primeira,
        "inicio": inicio,
        "cortes": cortes,
        "periodo": "",
        # Chave do semestre nos episodios de alarme (alarme_episodios).
        "data_inicial": str(ultima["data_inicial"] or ""),
        "data_final": str(ultima["data_final"] or ""),
    }


def carregar_contatos_registros(cursor: Any, inicio: date) -> dict[Par, list[dict[str, Any]]]:
    """Contatos de cada aluno/curso no semestre, em ordem de data."""
    contatos: dict[Par, list[dict[str, Any]]] = defaultdict(list)
    for row in cursor.execute(
        """
        SELECT aluno_id, curso_id, data_contato, canal, conseguiu_falar, motivo
        FROM contatos_aluno
        WHERE data_contato >= ?
        ORDER BY data_contato, registrado_em, id
        """,
        (inicio.isoformat(),),
    ).fetchall():
        dia = data_local(row[2])
        if dia is None:
            continue
        contatos[(int(row[0]), int(row[1]))].append({
            "data": dia,
            "canal": str(row[3] or CANAL_NAO_INFORMADO),
            "conseguiu_falar": int(row[4]) if row[4] is not None else None,
            "motivo": str(row[5]) if row[5] else None,
        })
    return contatos


def carregar_falou(cursor: Any, inicio: date) -> dict[Par, dict[date, int | None]]:
    """Conseguiu falar com o aluno no dia (contatos da equipe): 1 se em algum sim, 0 se so nao, None sem resposta."""
    saida: dict[Par, dict[date, int | None]] = defaultdict(dict)
    for par, registros in carregar_contatos_registros(cursor, inicio).items():
        for registro in registros:
            if registro["canal"] in CANAIS_AUTOMATICOS or registro["conseguiu_falar"] is None:
                continue
            atual = saida[par].get(registro["data"])
            saida[par][registro["data"]] = max(atual or 0, registro["conseguiu_falar"])
    return saida


def carregar_contatos(cursor: Any, inicio: date) -> dict[Par, dict[date, set[str]]]:
    """Dias de contato de cada aluno/curso no semestre, com os canais usados em cada dia."""
    contatos: dict[Par, dict[date, set[str]]] = defaultdict(lambda: defaultdict(set))
    for par, registros in carregar_contatos_registros(cursor, inicio).items():
        for registro in registros:
            contatos[par][registro["data"]].add(registro["canal"])
    return contatos


def carregar_alarmes_criticos(cursor: Any, primeira_id: int) -> dict[Par, AlarmeCritico]:
    """Primeiro alarme critico gravado no semestre de cada aluno/curso: dia da coleta e tipo.

    Usa os alarmes reais do portal (os mesmos da tela Alarmes). Coletas que
    falharam no meio ficam de fora, como no portal.
    """
    saida: dict[Par, AlarmeCritico] = {}
    ordem = {tipo: i for i, tipo in enumerate(PRIORIDADE_TIPO)}
    for row in cursor.execute(
        f"""
        SELECT a.aluno_id, a.curso_id, c.executada_em, a.tipo
        FROM alarmes a
        JOIN coletas c ON c.id = a.coleta_id
        WHERE a.coleta_id >= ?
          AND a.severidade = 'critico'
          AND c.id IN (SELECT id FROM coletas WHERE {COLETA_COMPLETA})
        """,
        (primeira_id,),
    ).fetchall():
        dia = data_local(row[2])
        if dia is None:
            continue
        par = (int(row[0]), int(row[1]))
        novo = AlarmeCritico(dia, str(row[3]))
        atual = saida.get(par)
        if atual is None or (novo.data, ordem.get(novo.tipo, 99)) < (atual.data, ordem.get(atual.tipo, 99)):
            saida[par] = novo
    return saida


def semanas_da_serie(
    referencia: date,
    corte: date,
    ate: date | None = None,
) -> list[tuple[int, str, str]]:
    """(semana, inicio, fim) de SEMANAS_ANTES semanas antes da referencia ate o corte.

    Depois da referencia, com `ate`, so semanas que terminam ate esse dia.
    """
    semanas: list[tuple[int, str, str]] = []
    seis_dias = timedelta(days=6)
    for semana in range(-SEMANAS_ANTES, 0):
        inicio = referencia + timedelta(days=7 * semana)
        semanas.append((semana, inicio.isoformat(), (inicio + seis_dias).isoformat()))

    semana = 1
    inicio = referencia + timedelta(days=1)
    while inicio <= corte:
        fim = inicio + seis_dias
        if ate is not None and fim > ate:
            break
        semanas.append((semana, inicio.isoformat(), fim.isoformat()))
        semana += 1
        inicio += timedelta(days=7)
    return semanas


def contatos_da_equipe(
    contatos: dict[Par, dict[date, set[str]]],
) -> dict[Par, dict[date, set[str]]]:
    """So os contatos da equipe: tudo menos o e-mail automatico, por dia."""
    saida: dict[Par, dict[date, set[str]]] = {}
    for par, dias in contatos.items():
        manuais = {dia: canais - CANAIS_AUTOMATICOS for dia, canais in dias.items() if canais - CANAIS_AUTOMATICOS}
        if manuais:
            saida[par] = manuais
    return saida


def intervalo_equipe(
    contatos: dict[Par, dict[date, set[str]]],
    alarmes_criticos: dict[Par, AlarmeCritico],
) -> int:
    """Mediana de dias do alarme critico ao 1o contato da equipe (contatos depois do alarme); 3 sem nenhum."""
    equipe = contatos_da_equipe(contatos)
    intervalos = [
        dias
        for par, por_dia in equipe.items()
        if par in alarmes_criticos and (dias := (min(por_dia) - alarmes_criticos[par].data).days) >= 0
    ]
    return round(median(intervalos)) if intervalos else 3


def intervalo_segundo_contato(
    contatos: dict[Par, dict[date, set[str]]],
    alarmes_criticos: dict[Par, AlarmeCritico],
) -> int:
    """Mediana de dias entre o 1o e o 2o contato da equipe (alunos com alarme critico); 7 sem nenhum 2o."""
    intervalos = [
        (datas[1] - datas[0]).days
        for par, dias in contatos_da_equipe(contatos).items()
        if par in alarmes_criticos and len(datas := sorted(dias)) >= 2
    ]
    return max(1, round(median(intervalos))) if intervalos else 7


def montar_series(
    contatos: dict[Par, dict[date, set[str]]],
    alarmes_criticos: dict[Par, AlarmeCritico],
    corte: date,
    alunos: dict[Par, dict[str, Any]] | None = None,
    intervalo_segundo: int | None = None,
    intervalo_alarme: int | None = None,
    falou: dict[Par, dict[date, int | None]] | None = None,
) -> list[dict[str, Any]]:
    """Series do contato da equipe x sem contato da equipe, so de quem teve alarme critico.

    O e-mail automatico sai para quase todos no dia do alarme, entao a
    pergunta e se o contato da equipe (ligacao, WhatsApp, conversa, e-mail
    manual, assistencia) muda alguma coisa alem dele:

    - contatado/primeiro: dia do 1o contato da equipe;
    - comparacao/primeiro: aluno sem contato da equipe ate intervalo_alarme dias
      depois do alarme (mediana do alarme ao 1o contato da equipe), alinhado
      nesse dia; quem recebe contato da equipe depois entra ate a semana anterior;
    - contatado/segundo: dia do 2o contato da equipe;
    - comparacao/segundo: um contato da equipe so ate intervalo_segundo dias
      depois dele (mediana entre o 1o e o 2o), alinhado nesse dia.

    Cada serie leva os recortes da tela: tipo do alarme, dias do alarme ao
    contato (negativo = antes do alarme critico), conseguiu falar, ingressante
    e auxilio estudantil.
    """
    series: list[dict[str, Any]] = []
    alunos = alunos or {}
    falou = falou or {}
    equipe = contatos_da_equipe(contatos)
    if intervalo_alarme is None:
        intervalo_alarme = intervalo_equipe(contatos, alarmes_criticos)
    if intervalo_segundo is None:
        intervalo_segundo = intervalo_segundo_contato(contatos, alarmes_criticos)

    def nova(par: Par, grupo: str, referencia: str, dia: date, total: int, canais: str,
             ate: date | None = None) -> None:
        alarme = alarmes_criticos[par]
        perfil = alunos.get(par, {})
        series.append({
            "par": par,
            "grupo": grupo,
            "referencia": referencia,
            "data": dia,
            "total": total,
            "canais": canais,
            "alarme_tipo": alarme.tipo,
            "dias_ate_contato": (dia - alarme.data).days if grupo == "contatado" else None,
            "falou": falou.get(par, {}).get(dia) if grupo == "contatado" else None,
            "ingressante": bool(perfil.get("ingressante")),
            "auxilio": bool(perfil.get("auxilio")),
            "semanas": semanas_da_serie(dia, corte, ate),
            "contagem": {},
        })

    for par, alarme in alarmes_criticos.items():
        dias = equipe.get(par, {})
        datas = sorted(dias)
        for referencia, dia in zip(REFERENCIAS, datas):
            nova(par, "contatado", referencia, dia, len(datas), ",".join(sorted(dias[dia])))

        # Sem contato da equipe ate o mesmo ponto depois do alarme.
        referencia = alarme.data + timedelta(days=intervalo_alarme)
        if referencia <= corte and (not datas or datas[0] > referencia):
            nova(par, "comparacao", "primeiro", referencia, len(datas), "",
                 datas[0] - timedelta(days=1) if datas else None)

        # Um contato da equipe so, ate a mesma distancia do 1o.
        if datas:
            referencia = datas[0] + timedelta(days=intervalo_segundo)
            if referencia <= corte and (len(datas) < 2 or datas[1] > referencia):
                nova(par, "comparacao", "segundo", referencia, len(datas), "",
                     datas[1] - timedelta(days=1) if len(datas) >= 2 else None)

    return series


def carregar_datas_aula(cursor: Any, inicio: date) -> tuple[dict[tuple[str, int], list[date]], dict[int, list[date]]]:
    """Datas de aula (ordenadas) por disciplina/curso (grade) e por turma."""
    por_disciplina: dict[tuple[str, int], list[date]] = defaultdict(list)
    for row in cursor.execute(
        """
        SELECT codigo_disciplina, curso_id, data_aula
        FROM disciplina_aulas
        WHERE data_aula >= ?
        ORDER BY codigo_disciplina, curso_id, data_aula
        """,
        (inicio.isoformat(),),
    ).fetchall():
        dia = data_local(row[2])
        if dia is None or row[1] is None:
            # Disciplina sem curso (curso_id NULL) fica fora desta análise.
            continue
        por_disciplina[(str(row[0]), int(row[1]))].append(dia)

    por_turma: dict[int, list[date]] = defaultdict(list)
    for row in cursor.execute(
        """
        SELECT id_turma, data_aula
        FROM turma_aulas
        WHERE data_aula >= ?
        ORDER BY id_turma, data_aula
        """,
        (inicio.isoformat(),),
    ).fetchall():
        dia = data_local(row[1])
        if dia is not None:
            por_turma[int(row[0])].append(dia)
    return por_disciplina, por_turma


def carregar_ultimas_chamadas(
    cursor: Any,
    primeira_id: int,
) -> tuple[dict[tuple[str, int], tuple[list[int], list[date]]], dict[int, tuple[list[int], list[date]]]]:
    """Ultima chamada por disciplina/curso e por turma, em cada coleta (ordem de coleta).

    turma_ultima_aula tem uma linha por curso da turma, todas com a mesma data.
    """
    por_disciplina: dict[tuple[str, int], tuple[list[int], list[date]]] = {}
    for row in cursor.execute(
        """
        SELECT codigo_disciplina, curso_id, coleta_id, data_ultima_aula
        FROM disciplina_ultima_aula
        WHERE coleta_id >= ?
          AND data_ultima_aula IS NOT NULL
          AND TRIM(data_ultima_aula) != ''
        ORDER BY codigo_disciplina, curso_id, coleta_id
        """,
        (primeira_id,),
    ).fetchall():
        dia = data_local(row[3])
        if dia is not None:
            coletas, datas = por_disciplina.setdefault((str(row[0]), int(row[1])), ([], []))
            coletas.append(int(row[2]))
            datas.append(dia)

    por_turma: dict[int, tuple[list[int], list[date]]] = {}
    for row in cursor.execute(
        """
        SELECT id_turma, coleta_id, MAX(data_ultima_aula)
        FROM turma_ultima_aula
        WHERE coleta_id >= ?
          AND data_ultima_aula IS NOT NULL
          AND TRIM(data_ultima_aula) != ''
        GROUP BY id_turma, coleta_id
        ORDER BY id_turma, coleta_id
        """,
        (primeira_id,),
    ).fetchall():
        dia = data_local(row[2])
        if dia is not None:
            coletas, datas = por_turma.setdefault(int(row[0]), ([], []))
            coletas.append(int(row[1]))
            datas.append(dia)
    return por_disciplina, por_turma


def ultima_chamada_ate(
    ultimas: dict[Any, tuple[list[int], list[date]]],
    chave: Any,
    coleta_id: int,
) -> date | None:
    """Ultima chamada da disciplina (ou turma) conhecida ate a coleta informada."""
    registro = ultimas.get(chave)
    if registro is None:
        return None
    coletas, datas = registro
    posicao = bisect_right(coletas, coleta_id) - 1
    if posicao < 0:
        return None
    return datas[posicao]


def carregar_alunos(cursor: Any, semestre: dict[str, Any]) -> dict[Par, dict[str, Any]]:
    """Alunos/curso do semestre com as Disciplinas e os recortes da tela.

    Usa a ultima coleta completa em que o aluno aparece. Por aluno: disciplinas
    (datas de aula ate a ultima chamada e o corte da coleta, faltas por dia),
    nivel do curso, ingressante (ingresso no periodo, ou no ano para os cursos
    anuais), auxilio estudantil e saiu (trancou ou sumiu da ultima coleta).
    """
    primeira_id = int(semestre["primeira_id"])
    ultima_id = int(semestre["ultima_id"])
    cortes: dict[int, date] = semestre["cortes"]
    periodo = str(semestre.get("periodo") or "")
    ingressos = {periodo, periodo[:4] + "/0"} if periodo else set()

    ultima_coleta: dict[Par, int] = {}
    for row in cursor.execute(
        f"""
        SELECT aluno_id, curso_id, MAX(coleta_id)
        FROM frequencia_curso
        WHERE coleta_id >= ?
          AND coleta_id IN (SELECT id FROM coletas WHERE {COLETA_COMPLETA})
        GROUP BY aluno_id, curso_id
        """,
        (primeira_id,),
    ).fetchall():
        ultima_coleta[(int(row[0]), int(row[1]))] = int(row[2])

    niveis = {int(r[0]): (str(r[1]) if r[1] else None) for r in cursor.execute("SELECT id, curso_nivel FROM cursos")}
    ingressantes = {
        (int(r[0]), int(r[1]))
        for r in cursor.execute("SELECT aluno_id, curso_id, ano_semestre_ingresso FROM aluno_cursos")
        if str(r[2] or "").strip() in ingressos
    }
    auxilio = {
        int(r[0]) for r in cursor.execute(
            "SELECT a.id FROM alunos a JOIN alunos_auxilio_estudantil x ON x.login = a.login"
        )
    }
    trancados = {
        (int(r[0]), int(r[1]))
        for r in cursor.execute("SELECT aluno_id, curso_id FROM alunos_trancados WHERE coleta_id = ?", (ultima_id,))
    }

    aulas_disciplina, aulas_turma = carregar_datas_aula(cursor, semestre["inicio"])
    ultimas_disciplina, ultimas_turma = carregar_ultimas_chamadas(cursor, primeira_id)

    pares_por_coleta: dict[int, set[Par]] = defaultdict(set)
    for par, coleta_id in ultima_coleta.items():
        pares_por_coleta[coleta_id].add(par)

    alunos: dict[Par, dict[str, Any]] = {}
    for coleta_id in sorted(pares_por_coleta):
        corte = cortes.get(coleta_id)
        if corte is None:
            continue
        pares = pares_por_coleta[coleta_id]

        faltas: dict[tuple[Par, str], set[date]] = defaultdict(set)
        for row in cursor.execute(
            "SELECT aluno_id, curso_id, codigo_disciplina, data_falta FROM faltas_dia WHERE coleta_id = ?",
            (coleta_id,),
        ).fetchall():
            par = (int(row[0]), int(row[1]))
            dia = data_local(row[3])
            if par in pares and dia is not None:
                faltas[(par, str(row[2]))].add(dia)

        disciplinas: dict[Par, list[Disciplina]] = defaultdict(list)
        # Todas as disciplinas da ultima coleta do aluno, inclusive trancadas (denominador por disciplina).
        codigos: dict[Par, set[str]] = defaultdict(set)
        for row in cursor.execute(
            """
            SELECT aluno_id, curso_id, codigo_disciplina, id_turma, COALESCE(TRIM(situacao), '')
            FROM frequencia_disciplina
            WHERE coleta_id = ?
            """,
            (coleta_id,),
        ).fetchall():
            par = (int(row[0]), int(row[1]))
            if par not in pares:
                continue
            codigo = str(row[2])
            codigos[par].add(codigo)
            if row[4]:
                continue
            id_turma = int(row[3]) if row[3] is not None else None
            datas = ultima = None
            if id_turma is not None:
                datas = aulas_turma.get(id_turma)
                ultima = ultima_chamada_ate(ultimas_turma, id_turma, coleta_id)
            if not datas or ultima is None:
                datas = aulas_disciplina.get((codigo, par[1]))
                ultima = ultima_chamada_ate(ultimas_disciplina, (codigo, par[1]), coleta_id)
            if not datas or ultima is None:
                continue
            disciplinas[par].append(
                Disciplina(codigo, datas, faltas.get((par, codigo), set()), min(ultima, corte))
            )

        for par in pares:
            alunos[par] = {
                "disciplinas": disciplinas.get(par, []),
                "codigos": codigos.get(par, set()),
                "nivel": niveis.get(par[1]),
                "ingressante": par in ingressantes,
                "auxilio": par[0] in auxilio,
                "saiu": coleta_id != ultima_id or par in trancados,
            }
    return alunos


def calcular_semanas(
    cursor: Any,
    series: list[dict[str, Any]],
    semestre: dict[str, Any],
    alunos: dict[Par, dict[str, Any]] | None = None,
) -> int:
    """Preenche (aulas, faltas) de cada semana de cada serie (so semanas com aula).

    Devolve quantos alunos das series nao tem frequencia no semestre.
    """
    alunos = alunos if alunos is not None else carregar_alunos(cursor, semestre)
    sem_dados: set[Par] = set()
    for serie in series:
        aluno = alunos.get(serie["par"])
        if aluno is None:
            sem_dados.add(serie["par"])
            continue
        for semana, inicio, fim in serie["semanas"]:
            aulas, faltas = presenca(aluno["disciplinas"], date.fromisoformat(inicio), date.fromisoformat(fim))
            if aulas:
                serie["contagem"][semana] = [aulas, faltas]
    return len(sem_dados)


def montar_indicadores(
    alunos: dict[Par, dict[str, Any]],
    contatos: dict[Par, list[dict[str, Any]]],
    inicio: date,
    corte: date,
    alarmes_criticos: dict[Par, AlarmeCritico] | None = None,
) -> list[dict[str, Any]]:
    """Uma linha por aluno/curso em risco ou com contato.

    Risco = primeiro alarme critico real (alarmes_criticos, tabela alarmes do
    portal); sem esse dicionario, a regra de referencia simulada (risco_referencia).

    O retorno so e classificado quando as 2 semanas seguintes cabem nos dados
    (ate o corte); antes disso fica None. dias_ate_contato e do risco ao
    primeiro contato do semestre: negativo = contatado antes de entrar em risco.
    """
    janela = timedelta(days=7 * SEMANAS_RETORNO)
    linhas: list[dict[str, Any]] = []
    for par, aluno in alunos.items():
        disciplinas = aluno["disciplinas"]
        registros = contatos.get(par, [])
        if alarmes_criticos is None:
            critico = primeiro_critico(simular_alarmes(disciplinas, inicio, corte))
        else:
            alarme = alarmes_criticos.get(par)
            critico = (alarme.tipo, alarme.data) if alarme else None
        if critico is None and not registros:
            continue

        linha: dict[str, Any] = {
            "par": par,
            "nivel": aluno["nivel"],
            "ingressante": aluno["ingressante"],
            "auxilio": aluno["auxilio"],
            "saiu": aluno["saiu"],
            "risco_tipo": None,
            "risco_data": None,
            "risco_semana": None,
            "antes": (0, 0),
            "retorno": (0, 0, None),
            "total_contatos": len(registros),
            "primeiro": None,
            "dias_ate_contato": None,
            "ultimo": None,
            "contato_retorno": (0, 0, None),
            "desde_contato": (0, 0),
            "manteve": (0, 0),
            "trajetoria": None,
        }
        if critico is not None:
            tipo, dia = critico
            aulas, faltas, classe = retorno_apos(disciplinas, dia)
            _, manteve, trajetoria = trajetoria_apos(disciplinas, dia, corte)
            linha.update({
                "risco_tipo": tipo,
                "risco_data": dia,
                "risco_semana": semana_do_semestre(inicio, dia),
                "antes": presenca(disciplinas, dia - janela, dia - timedelta(days=1)),
                "retorno": (aulas, faltas, classe if dia + janela <= corte else None),
                "manteve": manteve,
                "trajetoria": trajetoria,
            })
        if registros:
            primeiro, ultimo = registros[0], registros[-1]
            aulas, faltas, classe = retorno_apos(disciplinas, primeiro["data"])
            linha.update({
                "primeiro": primeiro,
                "ultimo": ultimo,
                "contato_retorno": (aulas, faltas, classe if primeiro["data"] + janela <= corte else None),
                "desde_contato": presenca(disciplinas, ultimo["data"] + timedelta(days=1), corte),
            })
            if critico is not None:
                linha["dias_ate_contato"] = (primeiro["data"] - critico[1]).days
        linhas.append(linha)
    return linhas


def carregar_criticos_disciplina(
    cursor: Any,
    semestre: dict[str, Any],
) -> dict[tuple[Par, str], tuple[str, date]]:
    """Primeiro alarme critico de cada aluno/curso em cada disciplina, dos episodios do semestre.

    No mesmo dia, o tipo segue PRIORIDADE_TIPO. Alarmes do curso (sem disciplina) ficam de fora.
    """
    ordem = {tipo: i for i, tipo in enumerate(PRIORIDADE_TIPO)}
    saida: dict[tuple[Par, str], tuple[str, date]] = {}
    for row in cursor.execute(
        """
        SELECT aluno_id, curso_id, codigo_disciplina, tipo, primeiro_critico
        FROM alarme_episodios
        WHERE semestre_inicio = ? AND semestre_fim = ?
          AND primeiro_critico IS NOT NULL
          AND codigo_disciplina <> ''
        """,
        (semestre.get("data_inicial", ""), semestre.get("data_final", "")),
    ).fetchall():
        dia = data_local(row[4])
        if dia is None:
            continue
        chave = ((int(row[0]), int(row[1])), str(row[2]))
        tipo = str(row[3])
        atual = saida.get(chave)
        if atual is None or (dia, ordem.get(tipo, 99)) < (atual[1], ordem.get(atual[0], 99)):
            saida[chave] = (tipo, dia)
    return saida


def montar_disciplinas(
    alunos: dict[Par, dict[str, Any]],
    criticos: dict[tuple[Par, str], tuple[str, date]],
    corte: date,
) -> list[dict[str, Any]]:
    """Trajetoria (semanas 1-2 e 3-4 apos o alarme critico) so na disciplina do alarme.

    Uma disciplina costuma ter um dia de aula por semana: o minimo por janela de 2
    semanas e MIN_AULAS_DISCIPLINA (2), nao os 3 dias da conta por aluno.
    """
    linhas: list[dict[str, Any]] = []
    for (par, codigo), (tipo, dia) in sorted(criticos.items()):
        aluno = alunos.get(par)
        if aluno is None:
            continue
        disciplina = next((d for d in aluno["disciplinas"] if d.codigo == codigo), None)
        if disciplina is None:
            continue
        retorno, manteve, trajetoria = trajetoria_apos([disciplina], dia, corte, MIN_AULAS_DISCIPLINA)
        linhas.append({
            "par": par,
            "codigo": codigo,
            "risco_tipo": tipo,
            "risco_data": dia,
            "retorno": retorno,
            "manteve": manteve,
            "trajetoria": trajetoria,
        })
    return linhas


def montar_totais(
    alunos: dict[Par, dict[str, Any]],
    nomes: dict[tuple[int, str], str],
) -> list[tuple[int, str, str | None, int]]:
    """(curso_id, codigo_disciplina, nome, alunos): por curso (codigo '') e por disciplina do curso.

    Curso: alunos vistos no semestre (inclusive os que sairam). Disciplina: alunos
    com a disciplina na ultima coleta em que apareceram (inclusive trancada).
    """
    por_curso: Counter[int] = Counter(par[1] for par in alunos)
    por_disciplina: Counter[tuple[int, str]] = Counter(
        (par[1], codigo) for par, aluno in alunos.items() for codigo in aluno.get("codigos", ())
    )
    totais: list[tuple[int, str, str | None, int]] = [
        (curso_id, "", None, total) for curso_id, total in sorted(por_curso.items())
    ]
    totais.extend(
        (curso_id, codigo, nomes.get((curso_id, codigo)), total)
        for (curso_id, codigo), total in sorted(por_disciplina.items())
    )
    return totais


def carregar_nomes_disciplinas(cursor: Any, coleta_id: int) -> dict[tuple[int, str], str]:
    """Nome de cada disciplina por curso, na ultima coleta completa do semestre."""
    nomes: dict[tuple[int, str], str] = {}
    for row in cursor.execute(
        """
        SELECT curso_id, codigo_disciplina, disciplina
        FROM frequencia_disciplina
        WHERE coleta_id = ?
        """,
        (coleta_id,),
    ).fetchall():
        if row[2]:
            nomes[(int(row[0]), str(row[1]))] = str(row[2])
    return nomes


def gravar_indicadores(
    cursor: Any,
    semestre: dict[str, Any],
    corte: date,
    total_alunos: int,
    linhas: list[dict[str, Any]],
    disciplinas: list[dict[str, Any]] | None = None,
    totais: list[tuple[int, str, str | None, int]] | None = None,
) -> int:
    """Substitui o acompanhamento anterior pelo novo."""
    cursor.execute("DELETE FROM acompanhamento_disciplinas")
    cursor.execute("DELETE FROM acompanhamento_totais")
    cursor.execute("DELETE FROM acompanhamento_alunos")
    cursor.execute("DELETE FROM acompanhamento_execucoes")
    cursor.execute(
        """
        INSERT INTO acompanhamento_execucoes (coleta_id, periodo, data_inicio, data_corte, total_alunos)
        VALUES (?, ?, ?, ?, ?)
        """,
        (semestre["ultima_id"], semestre.get("periodo") or "", semestre["inicio"].isoformat(),
         corte.isoformat(), total_alunos),
    )
    execucao_id = int(cursor.lastrowid)

    def iso(dia: date | None) -> str | None:
        return dia.isoformat() if dia else None

    cursor.executemany(
        """
        INSERT INTO acompanhamento_alunos (
            execucao_id, aluno_id, curso_id, nivel, ingressante, auxilio, saiu,
            risco_tipo, risco_data, risco_semana, antes_aulas, antes_faltas,
            retorno_aulas, retorno_faltas, retorno,
            total_contatos, primeiro_contato, primeiro_canal, dias_ate_contato,
            ultimo_contato, ultimo_canal, ultimo_falou, ultimo_motivo,
            contato_retorno_aulas, contato_retorno_faltas, contato_retorno,
            desde_contato_aulas, desde_contato_faltas,
            manteve_aulas, manteve_faltas, trajetoria
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        [
            (
                execucao_id, l["par"][0], l["par"][1], l["nivel"],
                int(l["ingressante"]), int(l["auxilio"]), int(l["saiu"]),
                l["risco_tipo"], iso(l["risco_data"]), l["risco_semana"],
                l["antes"][0], l["antes"][1],
                l["retorno"][0], l["retorno"][1], l["retorno"][2],
                l["total_contatos"],
                iso(l["primeiro"]["data"]) if l["primeiro"] else None,
                l["primeiro"]["canal"] if l["primeiro"] else None,
                l["dias_ate_contato"],
                iso(l["ultimo"]["data"]) if l["ultimo"] else None,
                l["ultimo"]["canal"] if l["ultimo"] else None,
                l["ultimo"]["conseguiu_falar"] if l["ultimo"] else None,
                l["ultimo"]["motivo"] if l["ultimo"] else None,
                l["contato_retorno"][0], l["contato_retorno"][1], l["contato_retorno"][2],
                l["desde_contato"][0], l["desde_contato"][1],
                l.get("manteve", (0, 0))[0], l.get("manteve", (0, 0))[1], l.get("trajetoria"),
            )
            for l in linhas
        ],
    )
    cursor.executemany(
        """
        INSERT INTO acompanhamento_disciplinas (
            execucao_id, aluno_id, curso_id, codigo_disciplina, risco_tipo, risco_data,
            retorno_aulas, retorno_faltas, manteve_aulas, manteve_faltas, trajetoria
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        [
            (
                execucao_id, d["par"][0], d["par"][1], d["codigo"], d["risco_tipo"], d["risco_data"].isoformat(),
                d["retorno"][0], d["retorno"][1], d["manteve"][0], d["manteve"][1], d["trajetoria"],
            )
            for d in disciplinas or []
        ],
    )
    cursor.executemany(
        """
        INSERT INTO acompanhamento_totais (execucao_id, curso_id, codigo_disciplina, disciplina, total_alunos)
        VALUES (?, ?, ?, ?, ?)
        """,
        [(execucao_id, curso_id, codigo, nome, total) for curso_id, codigo, nome, total in totais or []],
    )
    return execucao_id


def gravar(
    cursor: Any,
    semestre: dict[str, Any],
    semanas: int,
    min_aulas: int,
    series: list[dict[str, Any]],
    intervalo_segundo: int = 7,
    intervalo_alarme: int = 3,
) -> int:
    """Substitui a serie semanal anterior pela nova."""
    cursor.execute("DELETE FROM efeito_contatos_semanas")
    cursor.execute("DELETE FROM efeito_contatos_series")
    cursor.execute("DELETE FROM efeito_contatos_execucoes")
    corte = semestre["cortes"].get(semestre["ultima_id"])
    contatados = sum(1 for s in series if s["grupo"] == "contatado" and s["referencia"] == "primeiro")
    cursor.execute(
        """
        INSERT INTO efeito_contatos_execucoes (
            coleta_id, data_inicio, data_corte, janela_dias, min_aulas, total_eventos,
            intervalo_segundo, intervalo_equipe, executado_em
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, datetime('now', 'localtime'))
        """,
        (
            semestre["ultima_id"],
            semestre["inicio"].isoformat(),
            corte.isoformat() if corte else "",
            7 * semanas,
            min_aulas,
            contatados,
            intervalo_segundo,
            intervalo_alarme,
        ),
    )
    execucao_id = int(cursor.lastrowid)

    linhas: list[tuple[int, int, int, int]] = []
    for serie in series:
        cursor.execute(
            """
            INSERT INTO efeito_contatos_series (
                execucao_id, aluno_id, curso_id, grupo, referencia,
                data_referencia, total_contatos, canais,
                alarme_tipo, dias_ate_contato, falou, ingressante, auxilio
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            (
                execucao_id,
                serie["par"][0],
                serie["par"][1],
                serie["grupo"],
                serie["referencia"],
                serie["data"].isoformat(),
                serie["total"],
                serie["canais"],
                serie.get("alarme_tipo"),
                serie.get("dias_ate_contato"),
                serie.get("falou"),
                int(bool(serie.get("ingressante"))),
                int(bool(serie.get("auxilio"))),
            ),
        )
        serie_id = int(cursor.lastrowid)
        linhas.extend(
            (serie_id, semana, aulas, faltas)
            for semana, (aulas, faltas) in sorted(serie["contagem"].items())
        )
    cursor.executemany(
        "INSERT INTO efeito_contatos_semanas (serie_id, semana, aulas, faltas) VALUES (?, ?, ?, ?)",
        linhas,
    )
    return execucao_id


def taxas_antes_depois(
    serie: dict[str, Any],
    semanas: int,
    min_aulas: int,
) -> tuple[float, float] | None:
    """Taxas de faltas (%) nas N semanas antes e nas N depois; None sem aulas suficientes."""
    aulas_antes = faltas_antes = aulas_depois = faltas_depois = 0
    for semana, (aulas, faltas) in serie["contagem"].items():
        if -semanas <= semana <= -1:
            aulas_antes += aulas
            faltas_antes += faltas
        elif 1 <= semana <= semanas:
            aulas_depois += aulas
            faltas_depois += faltas
    if aulas_antes < min_aulas or aulas_depois < min_aulas:
        return None
    return 100 * faltas_antes / aulas_antes, 100 * faltas_depois / aulas_depois


def imprimir_resumo(series: list[dict[str, Any]], semanas: int, min_aulas: int) -> None:
    """Media das taxas de faltas antes e depois, por referencia e grupo."""
    print(f"\nSerie semanal: faltas nas {semanas} semanas antes x {semanas} depois (media dos analisados)")
    print("Referencia  Grupo        Alunos  Anal.   Antes  Depois  Variacao")
    for referencia in REFERENCIAS:
        for grupo in GRUPOS:
            lista = [s for s in series if s["referencia"] == referencia and s["grupo"] == grupo]
            if not lista:
                continue
            taxas = [t for t in (taxas_antes_depois(s, semanas, min_aulas) for s in lista) if t]
            if taxas:
                antes = mean(t[0] for t in taxas)
                depois = mean(t[1] for t in taxas)
                numeros = f"{antes:6.1f}%  {depois:5.1f}%  {depois - antes:+6.1f} p.p."
            else:
                numeros = "     -       -         -"
            print(f"{referencia:<11} {grupo:<12} {len(lista):>6}  {len(taxas):>5}  {numeros}")


def imprimir_indicadores(linhas: list[dict[str, Any]], total_alunos: int) -> None:
    """Funil (em risco, contatados, retorno) por situacao."""
    em_risco = [l for l in linhas if l["risco_tipo"]]
    contatados = [l for l in em_risco if l["primeiro"]]
    dias = [l["dias_ate_contato"] for l in contatados if l["dias_ate_contato"] is not None and l["dias_ate_contato"] >= 0]
    print(f"\nAlunos: {total_alunos}; com alarme critico: {len(em_risco)}; contatados: {len(contatados)}"
          + (f"; dias do risco ao contato (mediana): {median(dias):.0f}" if dias else ""))
    print("Situacao              Em risco  Contat.  Medidos  Voltou  Parcial  Nao voltou")
    for tipo in TIPOS:
        grupo = [l for l in em_risco if l["risco_tipo"] == tipo]
        medidos = Counter(l["retorno"][2] for l in grupo if l["retorno"][2])
        total = sum(medidos.values())
        print(
            f"{tipo:<21} {len(grupo):>8}  {sum(1 for l in grupo if l['primeiro']):>7}  {total:>7}  "
            + "  ".join(f"{medidos[c]:>6}" for c in ("voltou", "parcial", "nao_voltou"))
        )


def imprimir_trajetorias(indicadores: list[dict[str, Any]], disciplinas: list[dict[str, Any]]) -> None:
    """Voltou e manteve (semanas 1-2 e 3-4 apos o alarme critico), por aluno e por disciplina."""
    for rotulo, linhas in (("Alunos", [l for l in indicadores if l["risco_tipo"]]), ("Disciplinas", disciplinas)):
        contagem = Counter(l.get("trajetoria") or "aguardando" for l in linhas)
        print(
            f"{rotulo} com alarme critico: {len(linhas)}; "
            + ", ".join(f"{nome} {contagem[nome]}" for nome in
                        ("voltou_manteve", "voltou_recaiu", "nao_voltou", "sem_aulas", "aguardando"))
        )


def main(argv: list[str] | None = None) -> int:
    """Ponto de entrada."""
    parser = argparse.ArgumentParser(description="Acompanhamento dos alunos em risco e efeito dos contatos.")
    parser.add_argument(
        "--semanas",
        type=int,
        default=2,
        help="Semanas antes e depois comparadas na serie semanal (padrao 2).",
    )
    parser.add_argument(
        "--min-aulas",
        type=int,
        default=3,
        help="Minimo de aulas antes e depois para o aluno entrar na serie semanal (padrao 3).",
    )
    args = parser.parse_args(argv)
    if not 1 <= args.semanas <= SEMANAS_ANTES or args.min_aulas < 1:
        print(
            f"Erro: --semanas deve ficar entre 1 e {SEMANAS_ANTES} e --min-aulas ser positivo.",
            file=sys.stderr,
        )
        return 1

    inicio_execucao = time.monotonic()
    conn = conectar()
    cursor = conn.cursor()
    # Episodios de alarme em dia (o pipeline ja faz a cada coleta): a trajetoria por
    # disciplina usa o primeiro alarme critico de cada episodio.
    try:
        episodios = atualizar_episodios(conn)
        if episodios.get("coletas"):
            print(f"Episodios de alarme: {episodios['coletas']} coleta(s) nova(s) processada(s).")
    except Exception as error:  # noqa: BLE001
        print(f"Aviso: episodios de alarme nao atualizados ({error}).", file=sys.stderr)
    try:
        semestre = semestre_atual(cursor)
        if semestre is None:
            print("Erro: nenhuma coleta no banco.", file=sys.stderr)
            return 1
        semestre["periodo"] = (carregar_config_api().get("api_periodo_letivo") or "").strip()
        corte = semestre["cortes"].get(semestre["ultima_id"]) or date.today()

        print("Acompanhamento dos alunos em risco e efeito dos contatos")
        print(f"Semestre {semestre['periodo'] or '?'} desde {semestre['inicio']:%d/%m/%Y}; "
              f"coletas {semestre['primeira_id']} a {semestre['ultima_id']}; dados ate {corte:%d/%m/%Y}")

        alunos = carregar_alunos(cursor, semestre)
        registros = carregar_contatos_registros(cursor, semestre["inicio"])
        alarmes = carregar_alarmes_criticos(cursor, semestre["primeira_id"])
        indicadores = montar_indicadores(alunos, registros, semestre["inicio"], corte, alarmes)
        disciplinas = montar_disciplinas(alunos, carregar_criticos_disciplina(cursor, semestre), corte)
        totais = montar_totais(alunos, carregar_nomes_disciplinas(cursor, semestre["ultima_id"]))
        gravar_indicadores(cursor, semestre, corte, len(alunos), indicadores, disciplinas, totais)

        contatos = carregar_contatos(cursor, semestre["inicio"])
        intervalo = intervalo_segundo_contato(contatos, alarmes)
        intervalo_alarme = intervalo_equipe(contatos, alarmes)
        series = montar_series(
            contatos, alarmes, corte, alunos, intervalo, intervalo_alarme,
            carregar_falou(cursor, semestre["inicio"]),
        )
        sem_dados = calcular_semanas(cursor, series, semestre, alunos)
        if sem_dados:
            print(f"Contatados sem frequencia no semestre (fora da serie): {sem_dados}")
        execucao_id = gravar(cursor, semestre, args.semanas, args.min_aulas, series, intervalo, intervalo_alarme)
        conn.commit()
    except Exception as error:  # noqa: BLE001
        conn.rollback()
        print(f"Erro: {error}", file=sys.stderr)
        return 1
    finally:
        fechar()

    imprimir_indicadores(indicadores, len(alunos))
    imprimir_trajetorias(indicadores, disciplinas)
    imprimir_resumo(series, args.semanas, args.min_aulas)
    print(f"\nExecucao #{execucao_id} gravada em {time.monotonic() - inicio_execucao:.0f}s.")
    print("Tela: /index.php/acompanhamento")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
