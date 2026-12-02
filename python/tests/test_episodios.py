"""Episodios de alarme: mesmo episodio, resolvido, recaida, desfechos e acoes.

Usa SQLite em memoria com config/schema.sql; nao le data/mapa.db nem a API.

    python3 -m unittest discover python/tests
"""

from __future__ import annotations

import json
import sqlite3
import sys
import unittest
from datetime import date, timedelta
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import db  # noqa: E402
import gerar_episodios as ge  # noqa: E402
from config_alarmes import PADRAO  # noqa: E402

SEMESTRE = ("2026-08-03", "2026-12-18")


def coleta(cid: int, dia: date) -> ge.Coleta:
    return ge.Coleta(cid, dia, f"{dia.isoformat()} 20:00:00", SEMESTRE)


def chave(aluno: int, tipo: str = "percentual_baixo", codigo: str = "X") -> ge.Chave:
    return (aluno, 1, codigo, tipo)


class DecisaoTest(unittest.TestCase):
    def episodio_ausente(self, ausente: date) -> ge.Episodio:
        ep = ge.Episodio(chave(1), SEMESTRE, 1, date(2026, 9, 1), 1, date(2026, 9, 8), 2)
        ep.status = "observacao"
        ep.ausente_desde = ausente
        return ep

    def test_so_decide_depois_de_14_dias(self) -> None:
        ep = self.episodio_ausente(date(2026, 9, 15))
        situacao = ge.Situacao(aulas=10)
        self.assertIsNone(ge.decidir_fechamento(ep, situacao, date(2026, 9, 28)))
        self.assertEqual(ge.decidir_fechamento(ep, situacao, date(2026, 9, 29)), "resolvido")

    def test_desfechos(self) -> None:
        ep = self.episodio_ausente(date(2026, 9, 1))
        dia = date(2026, 9, 20)
        self.assertEqual(ge.decidir_fechamento(ep, ge.Situacao(trancou=True, aulas=10), dia), "trancou")
        self.assertEqual(ge.decidir_fechamento(ep, ge.Situacao(regra_mudou=True, aulas=10), dia), "regra_mudou")
        self.assertEqual(ge.decidir_fechamento(ep, ge.Situacao(no_curso=False, aulas=10), dia), "saiu")
        self.assertEqual(ge.decidir_fechamento(ep, ge.Situacao(cursando=False, aulas=10), dia), "saiu")
        # Sem aulas lancadas no periodo: pode ter sumido so por falta de chamada.
        self.assertIsNone(ge.decidir_fechamento(ep, ge.Situacao(aulas=2), dia))


class EstadoTest(unittest.TestCase):
    def test_ausencia_curta_e_o_mesmo_episodio(self) -> None:
        estado = ge.Estado(SEMESTRE)
        estado.aplicar_presencas(coleta(1, date(2026, 9, 1)), {chave(1): ge.Presenca()})
        observando = estado.aplicar_presencas(coleta(2, date(2026, 9, 5)), {})
        self.assertEqual([e.status for e in observando], ["observacao"])
        estado.aplicar_presencas(coleta(3, date(2026, 9, 10)), {chave(1): ge.Presenca()})
        self.assertEqual(len(estado.todos), 1)
        ep = estado.todos[0]
        self.assertEqual((ep.status, ep.ausente_desde, ep.numero, ep.ultima_presenca),
                         ("ativo", None, 1, date(2026, 9, 10)))

    def test_resolvido_e_recaida(self) -> None:
        estado = ge.Estado(SEMESTRE)
        estado.aplicar_presencas(coleta(1, date(2026, 9, 1)), {chave(1): ge.Presenca()})
        [ep] = estado.aplicar_presencas(coleta(2, date(2026, 9, 8)), {})
        estado.encerrar(ep, "resolvido")
        estado.aplicar_presencas(coleta(3, date(2026, 10, 1)), {chave(1): ge.Presenca()})
        primeiro, segundo = estado.todos
        self.assertEqual((primeiro.desfecho, primeiro.fim, primeiro.recaiu, primeiro.recaiu_em),
                         ("resolvido", date(2026, 9, 8), True, date(2026, 10, 1)))
        self.assertEqual((segundo.numero, segundo.recaida, segundo.inicio), (2, True, date(2026, 10, 1)))

    def test_trancou_nao_marca_recaida(self) -> None:
        estado = ge.Estado(SEMESTRE)
        estado.aplicar_presencas(coleta(1, date(2026, 9, 1)), {chave(1): ge.Presenca()})
        [ep] = estado.aplicar_presencas(coleta(2, date(2026, 9, 8)), {})
        estado.encerrar(ep, "trancou")
        estado.aplicar_presencas(coleta(3, date(2026, 10, 1)), {chave(1): ge.Presenca()})
        self.assertEqual([(e.numero, e.recaida, e.recaiu) for e in estado.todos], [(1, False, False), (2, False, False)])

    def test_severidade_e_primeiro_critico(self) -> None:
        estado = ge.Estado(SEMESTRE)
        estado.aplicar_presencas(coleta(1, date(2026, 9, 1)), {chave(1): ge.Presenca("alto", "Calculo", 10)})
        estado.aplicar_presencas(coleta(2, date(2026, 9, 8)), {chave(1): ge.Presenca("critico")})
        estado.aplicar_presencas(coleta(3, date(2026, 9, 15)), {chave(1): ge.Presenca("alto")})
        ep = estado.todos[0]
        self.assertEqual((ep.severidade_max, ep.primeiro_critico, ep.disciplina, ep.id_turma),
                         ("critico", date(2026, 9, 8), "Calculo", 10))

    def test_mudanca_de_semestre_encerra_os_abertos(self) -> None:
        estado = ge.Estado(SEMESTRE)
        estado.aplicar_presencas(coleta(1, date(2026, 9, 1)), {chave(1): ge.Presenca(), chave(2): ge.Presenca()})
        estado.aplicar_presencas(coleta(2, date(2026, 9, 8)), {chave(1): ge.Presenca()})
        estado.encerrar_semestre()
        self.assertEqual({e.chave[0]: (e.status, e.desfecho, e.fim) for e in estado.todos}, {
            1: ("encerrado", "fim_semestre", date(2026, 9, 8)),
            2: ("encerrado", "fim_semestre", date(2026, 9, 8)),
        })


def banco() -> sqlite3.Connection:
    conn = sqlite3.connect(":memory:")
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    db.garantir_schema(conn)
    conn.commit()
    return conn


# Coletas semanais; a 8 falhou no meio (nao conta).
COLETAS = [
    (1, date(2026, 9, 1)), (2, date(2026, 9, 8)), (3, date(2026, 9, 15)), (4, date(2026, 9, 22)),
    (5, date(2026, 9, 29)), (6, date(2026, 10, 6)), (7, date(2026, 10, 13)), (8, date(2026, 10, 14)),
    (9, date(2026, 10, 20)),
]
FALHOU = {8}


class EpisodiosNoBancoTest(unittest.TestCase):
    """Cenario por aluno (curso 1, disciplina X, turma 10, aulas todo dia util):

    1: percentual_baixo nas coletas 1-2, some de 3 a 6, volta na 7: resolvido + recaida.
    2: some so na coleta 2 (7 dias) e volta: o mesmo episodio; critico na coleta 4.
    3: some na 3 e tranca o curso: trancou.
    4: turma 20 sem chamada lancada depois de 05/09: continua em observacao.
    5: alarme do curso (faltas_4dias) so na coleta 1: resolvido pelas aulas das disciplinas.
    6: faltas_3semanas nas coletas 1-2; a regra muda antes da 3: regra_mudou.
    """

    def setUp(self) -> None:
        self.conn = banco()
        cur = self.conn.cursor()
        cur.execute("INSERT INTO cursos (id, nome_curso) VALUES (1, 'Curso A')")
        cur.executemany("INSERT INTO alunos (id, login, matricula, nome) VALUES (?, ?, ?, ?)",
                        [(i, f"a{i}", str(i), f"Aluno {i}") for i in range(1, 7)])
        cur.executemany("INSERT INTO turmas (id_turma, codigo_disciplina, disciplina) VALUES (?, 'X', 'X')",
                        [(10,), (20,)])
        dia = date(2026, 8, 3)
        while dia <= date(2026, 12, 18):
            if dia.weekday() < 5:
                cur.executemany("INSERT INTO turma_aulas (id_turma, data_aula) VALUES (?, ?)",
                                [(10, dia.isoformat()), (20, dia.isoformat())])
            dia += timedelta(days=1)
        self.ids_alarme: dict[tuple[int, int, str], int] = {}
        for cid, dia in COLETAS:
            cur.execute(
                "INSERT INTO coletas (id, executada_em, data_inicial, data_final, status) VALUES (?, ?, ?, ?, ?)",
                (cid, f"{dia.isoformat()} 20:00:00", *SEMESTRE, "falhou" if cid in FALHOU else "completa"),
            )
            # Chamada lancada ate a vespera; a turma 20 parou em 05/09.
            cur.executemany(
                "INSERT INTO turma_ultima_aula (coleta_id, id_turma, curso_id, data_ultima_aula) VALUES (?, ?, 1, ?)",
                [(cid, 10, (dia - timedelta(days=1)).isoformat()), (cid, 20, "2026-09-05")],
            )
            for aluno in range(1, 7):
                if aluno == 3 and cid >= 5:
                    cur.execute("INSERT INTO alunos_trancados (coleta_id, aluno_id, curso_id, login, status_discente) "
                                "VALUES (?, 3, 1, 'a3', 'TRANCADO')", (cid,))
                    continue
                cur.execute("INSERT INTO frequencia_curso (coleta_id, aluno_id, curso_id) VALUES (?, ?, 1)", (cid, aluno))
                cur.execute(
                    "INSERT INTO frequencia_disciplina (coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina, id_turma) "
                    "VALUES (?, ?, 1, 'X', 'X', ?)",
                    (cid, aluno, 20 if aluno == 4 else 10),
                )
        presencas = {
            1: [1, 2, 7, 9],
            2: [1, 3, 4, 5, 6, 7, 9],
            3: [1, 2],
            4: [1],
            5: [1],
            6: [1, 2],
        }
        for aluno, coletas in presencas.items():
            tipo = {5: "faltas_4dias", 6: "faltas_3semanas"}.get(aluno, "percentual_baixo")
            codigo = "" if aluno == 5 else "X"
            for cid in coletas:
                severidade = "critico" if aluno == 2 and cid >= 4 else "alto"
                cur.execute(
                    "INSERT INTO alarmes (coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina, tipo, "
                    "severidade, mensagem, id_turma) VALUES (?, ?, 1, ?, 'X', ?, ?, 'm', ?)",
                    (cid, aluno, codigo, tipo, severidade, None if aluno == 5 else (20 if aluno == 4 else 10)),
                )
                self.ids_alarme[(aluno, cid, tipo)] = int(cur.lastrowid)
        # Regra das 3 semanas alterada entre a coleta 2 (08/09) e a 3 (15/09).
        config = dict(PADRAO)
        cur.execute("INSERT INTO alarme_config_historico (config_json, salvo_em) VALUES (?, '2026-09-10 10:00:00')",
                    (json.dumps(config),))
        config["faltas_semanas_total"] = 4
        cur.execute("INSERT INTO alarme_config_historico (config_json, salvo_em) VALUES (?, '2026-09-14 10:00:00')",
                    (json.dumps(config),))
        self.conn.commit()

    def contato(self, aluno: int, dia: str, canal: str, codigo: str | None = None,
                vinculos: list[tuple[int, int, str, str] | int] | None = None) -> int:
        cur = self.conn.execute(
            "INSERT INTO contatos_aluno (aluno_id, curso_id, data_contato, canal, origem, codigo_disciplina) "
            "VALUES (?, 1, ?, ?, ?, ?)",
            (aluno, dia, canal, "automatico" if canal == "email_automatico" else "manual", codigo),
        )
        contato_id = int(cur.lastrowid)
        for vinculo in vinculos or []:
            if isinstance(vinculo, int):
                # Vinculo antigo, sem chave, para uma linha de alarme que ja nao existe.
                self.conn.execute("INSERT INTO contato_alarmes (contato_id, alarme_id) VALUES (?, ?)",
                                  (contato_id, vinculo))
            else:
                aluno_v, cid, codigo_v, tipo = vinculo
                self.conn.execute(
                    "INSERT INTO contato_alarmes (contato_id, alarme_id, aluno_id, curso_id, codigo_disciplina, tipo) "
                    "VALUES (?, ?, ?, 1, ?, ?)",
                    (contato_id, self.ids_alarme[(aluno_v, cid, tipo)], aluno_v, codigo_v, tipo),
                )
        self.conn.commit()
        return contato_id

    def episodios(self) -> dict[tuple[int, int], dict]:
        return {
            (int(r["aluno_id"]), int(r["numero"])): dict(r)
            for r in self.conn.execute(
                "SELECT aluno_id, numero, tipo, inicio, ultima_presenca, status, ausente_desde, desfecho, fim, "
                "recaida, recaiu, recaiu_em, primeiro_critico, severidade_max, aulas_ausente, acoes_auto, "
                "acoes_equipe, primeira_acao, primeira_acao_equipe FROM alarme_episodios"
            )
        }

    def test_desfechos_de_cada_aluno(self) -> None:
        resumo = ge.atualizar_episodios(self.conn)
        self.assertEqual(resumo["coletas"], 8)
        ep = self.episodios()
        self.assertEqual(sorted(ep), [(1, 1), (1, 2), (2, 1), (3, 1), (4, 1), (5, 1), (6, 1)])
        self.assertEqual(
            {k: (v["status"], v["desfecho"], v["fim"]) for k, v in ep.items()},
            {
                (1, 1): ("encerrado", "resolvido", "2026-09-15"),
                (1, 2): ("ativo", None, None),
                (2, 1): ("ativo", None, None),
                (3, 1): ("encerrado", "trancou", "2026-09-15"),
                (4, 1): ("observacao", None, None),
                (5, 1): ("encerrado", "resolvido", "2026-09-08"),
                (6, 1): ("encerrado", "regra_mudou", "2026-09-15"),
            },
        )
        self.assertEqual((ep[(1, 1)]["recaiu"], ep[(1, 1)]["recaiu_em"], ep[(1, 2)]["recaida"]), (1, "2026-10-13", 1))
        self.assertEqual((ep[(2, 1)]["inicio"], ep[(2, 1)]["primeiro_critico"], ep[(2, 1)]["severidade_max"]),
                         ("2026-09-01", "2026-09-22", "critico"))
        # 15/09 a 28/09 (chamada ate a vespera da coleta de 29/09): 10 dias uteis.
        self.assertEqual(ep[(1, 1)]["aulas_ausente"], 10)
        self.assertEqual(ep[(4, 1)]["aulas_ausente"], 0)

    def test_incremental_igual_a_refazer(self) -> None:
        # Primeiro so ate a coleta 4; depois o resto, como no pipeline.
        self.conn.execute("UPDATE coletas SET status = 'em_andamento' WHERE id > 4 AND status = 'completa'")
        self.conn.commit()
        self.assertEqual(ge.atualizar_episodios(self.conn)["coletas"], 4)
        self.conn.execute("UPDATE coletas SET status = 'completa' WHERE id > 4 AND id NOT IN (8)")
        self.conn.commit()
        self.assertEqual(ge.atualizar_episodios(self.conn)["coletas"], 4)
        self.assertEqual(ge.atualizar_episodios(self.conn)["coletas"], 0)
        incremental = self.episodios()
        ge.atualizar_episodios(self.conn, refazer=True)
        self.assertEqual(self.episodios(), incremental)

    def test_volta_depois_de_14_dias_sem_coleta_no_meio(self) -> None:
        # Pipeline parado (coletas 4 a 6 falharam): o alarme do aluno 1 falta na coleta de
        # 15/09 e ja esta de volta na seguinte, de 13/10. Nenhuma coleta confirmou a
        # resolucao no meio; o intervalo (28 dias, com aulas) decide na volta.
        self.conn.execute("UPDATE coletas SET status = 'falhou' WHERE id IN (4, 5, 6)")
        self.conn.commit()
        ge.atualizar_episodios(self.conn)
        ep = self.episodios()
        self.assertEqual((ep[(1, 1)]["desfecho"], ep[(1, 2)]["recaida"]), ("resolvido", 1))

    def test_acoes_do_episodio(self) -> None:
        self.contato(1, "2026-09-02", "email_automatico", vinculos=[(1, 1, "X", "percentual_baixo")])
        self.contato(1, "2026-09-10", "whatsapp")  # sem vinculo e sem disciplina: conta
        self.contato(1, "2026-10-14", "email_automatico", vinculos=[(1, 7, "X", "percentual_baixo")])
        self.contato(2, "2026-09-03", "telefone", codigo="Y")  # outra disciplina: nao conta
        self.contato(2, "2026-09-04", "email_automatico", vinculos=[(6, 1, "X", "faltas_3semanas")])
        self.contato(2, "2026-09-20", "email_automatico", vinculos=[99999])  # vinculo sem chave: vale a disciplina
        ge.atualizar_episodios(self.conn)
        ep = self.episodios()
        self.assertEqual(
            (ep[(1, 1)]["acoes_auto"], ep[(1, 1)]["acoes_equipe"], ep[(1, 1)]["primeira_acao"],
             ep[(1, 1)]["primeira_acao_equipe"]),
            (1, 1, "2026-09-02", "2026-09-10"),
        )
        self.assertEqual((ep[(1, 2)]["acoes_auto"], ep[(1, 2)]["acoes_equipe"]), (1, 0))
        self.assertEqual((ep[(2, 1)]["acoes_auto"], ep[(2, 1)]["acoes_equipe"]), (1, 0))

        # Contato registrado depois, com data retroativa: entra na proxima rodada.
        self.contato(1, "2026-09-05", "presencial")
        ge.atualizar_episodios(self.conn)
        self.assertEqual(self.episodios()[(1, 1)]["acoes_equipe"], 2)


class ChaveDoVinculoTest(unittest.TestCase):
    def test_migracao_preenche_a_chave_dos_vinculos_antigos(self) -> None:
        conn = banco()
        conn.execute("INSERT INTO coletas (id) VALUES (1)")
        conn.execute("INSERT INTO cursos (id, nome_curso) VALUES (1, 'Curso A')")
        conn.execute("INSERT INTO alunos (id, login, matricula, nome) VALUES (1, 'a1', '1', 'Um')")
        conn.execute("INSERT INTO alarmes (id, coleta_id, aluno_id, curso_id, codigo_disciplina, tipo, mensagem) "
                     "VALUES (5, 1, 1, 1, 'X', 'percentual_baixo', 'm')")
        conn.execute("INSERT INTO contatos_aluno (id, aluno_id, curso_id, data_contato, canal) "
                     "VALUES (1, 1, 1, '2026-09-02', 'email_automatico')")
        conn.executemany("INSERT INTO contato_alarmes (contato_id, alarme_id) VALUES (1, ?)", [(5,), (6,)])
        conn.execute("DELETE FROM configuracoes WHERE chave = ?", (db.CHAVE_VINCULOS_COM_CHAVE,))
        db.garantir_schema(conn)
        self.assertEqual(
            [tuple(r) for r in conn.execute(
                "SELECT alarme_id, aluno_id, curso_id, codigo_disciplina, tipo FROM contato_alarmes ORDER BY alarme_id"
            )],
            [(5, 1, 1, "X", "percentual_baixo"), (6, None, None, None, None)],
        )


if __name__ == "__main__":
    unittest.main()
