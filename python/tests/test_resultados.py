"""Trajetoria depois do alarme critico (voltou e manteve, recaiu) e o que vai para a tela de resultados.

Usa SQLite em memoria com config/schema.sql; nao le data/mapa.db nem a API.

    python3 -m unittest discover python/tests
"""

from __future__ import annotations

import sqlite3
import sys
import unittest
from datetime import date, timedelta
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import db  # noqa: E402
import gerar_efeito_contatos as gec  # noqa: E402
from risco_referencia import Disciplina, trajetoria_apos  # noqa: E402

REFERENCIA = date(2026, 9, 7)  # segunda-feira
CORTE = date(2026, 11, 30)


def dias_uteis(inicio: date, fim: date) -> list[date]:
    saida = []
    dia = inicio
    while dia <= fim:
        if dia.weekday() < 5:
            saida.append(dia)
        dia += timedelta(days=1)
    return saida


AULAS = dias_uteis(date(2026, 8, 3), date(2026, 12, 18))
SEMANAS_1_2 = dias_uteis(REFERENCIA + timedelta(days=1), REFERENCIA + timedelta(days=14))
SEMANAS_3_4 = dias_uteis(REFERENCIA + timedelta(days=15), REFERENCIA + timedelta(days=28))


class TrajetoriaTest(unittest.TestCase):
    def trajetoria(self, faltas: set[date], corte: date = CORTE, aulas: list[date] = AULAS, minimo: int = 3):
        return trajetoria_apos([Disciplina("X", aulas, faltas)], REFERENCIA, corte, minimo)[2]

    def test_classes(self) -> None:
        self.assertEqual(self.trajetoria(set()), "voltou_manteve")
        self.assertEqual(self.trajetoria(set(SEMANAS_3_4[:4])), "voltou_recaiu")
        self.assertEqual(self.trajetoria(set(SEMANAS_1_2[:3])), "nao_voltou")
        # Voltou nas semanas 1-2 (2 faltas em 10 = 80%) e manteve nas 3-4 (1 em 10).
        self.assertEqual(self.trajetoria(set(SEMANAS_1_2[:2]) | {SEMANAS_3_4[0]}), "voltou_manteve")

    def test_so_com_as_quatro_semanas_nos_dados(self) -> None:
        self.assertIsNone(self.trajetoria(set(SEMANAS_1_2), corte=REFERENCIA + timedelta(days=27)))
        self.assertEqual(self.trajetoria(set(SEMANAS_1_2), corte=REFERENCIA + timedelta(days=28)), "nao_voltou")

    def test_disciplina_semanal_precisa_de_minimo_menor(self) -> None:
        segundas = [d for d in AULAS if d.weekday() == 0]
        self.assertEqual(self.trajetoria(set(), aulas=segundas), "sem_aulas")
        self.assertEqual(self.trajetoria(set(), aulas=segundas, minimo=2), "voltou_manteve")
        self.assertEqual(
            trajetoria_apos([Disciplina("X", segundas, set())], REFERENCIA, CORTE, 2)[:2],
            ((2, 0), (2, 0)),
        )


class IndicadoresTest(unittest.TestCase):
    def alunos(self) -> dict:
        x = Disciplina("X", AULAS, set(SEMANAS_3_4[:5]), fim=CORTE)
        y = Disciplina("Y", [d for d in AULAS if d.weekday() == 2], set(), fim=CORTE)
        base = {"nivel": "S", "ingressante": False, "auxilio": False, "saiu": False}
        return {
            (1, 1): {**base, "disciplinas": [x, y], "codigos": {"X", "Y"}},
            (2, 1): {**base, "disciplinas": [y], "codigos": {"Y", "Z"}},
            (3, 2): {**base, "disciplinas": [], "codigos": set()},
        }

    def test_trajetoria_do_aluno(self) -> None:
        criticos = {(1, 1): gec.AlarmeCritico(REFERENCIA, "percentual_baixo")}
        linhas = {l["par"]: l for l in gec.montar_indicadores(self.alunos(), {}, date(2026, 8, 3), CORTE, criticos)}
        self.assertEqual(sorted(linhas), [(1, 1)])
        # Semanas 1-2: 15 aulas (X todo dia + Y as quartas), sem falta; semanas 3-4: 5 faltas em 12.
        self.assertEqual((linhas[(1, 1)]["trajetoria"], linhas[(1, 1)]["manteve"]), ("voltou_recaiu", (12, 5)))

    def test_trajetoria_por_disciplina(self) -> None:
        criticos = {((1, 1), "X"): ("percentual_baixo", REFERENCIA), ((1, 1), "Y"): ("faltas_3semanas", REFERENCIA),
                    ((2, 1), "Z"): ("percentual_baixo", REFERENCIA)}
        linhas = {(l["par"], l["codigo"]): l for l in gec.montar_disciplinas(self.alunos(), criticos, CORTE)}
        # Z nao tem aulas na analise do aluno 2: fica de fora.
        self.assertEqual(sorted(linhas), [((1, 1), "X"), ((1, 1), "Y")])
        self.assertEqual(linhas[((1, 1), "X")]["trajetoria"], "voltou_recaiu")
        # Y tem aula so as quartas: 2 por janela, o minimo da disciplina.
        self.assertEqual((linhas[((1, 1), "Y")]["trajetoria"], linhas[((1, 1), "Y")]["retorno"]),
                         ("voltou_manteve", (2, 0)))

    def test_totais_por_curso_e_disciplina(self) -> None:
        totais = gec.montar_totais(self.alunos(), {(1, "X"): "Calculo"})
        self.assertEqual(totais, [
            (1, "", None, 2), (2, "", None, 1),
            (1, "X", "Calculo", 1), (1, "Y", None, 2), (1, "Z", None, 1),
        ])


class GravacaoTest(unittest.TestCase):
    def setUp(self) -> None:
        self.conn = sqlite3.connect(":memory:")
        self.conn.row_factory = sqlite3.Row
        self.conn.execute("PRAGMA foreign_keys = ON")
        db.garantir_schema(self.conn)
        self.conn.execute("INSERT INTO cursos (id, nome_curso) VALUES (1, 'Curso A')")
        self.conn.executemany("INSERT INTO alunos (id, login, matricula, nome) VALUES (?, ?, ?, ?)",
                              [(1, "a1", "1", "Um"), (2, "a2", "2", "Dois")])
        self.semestre = {"ultima_id": 1, "inicio": date(2026, 8, 3), "periodo": "2026/2",
                         "data_inicial": "2026-08-03", "data_final": "2026-12-18"}

    def test_primeiro_critico_por_disciplina_vem_dos_episodios(self) -> None:
        episodio = (
            "INSERT INTO alarme_episodios (semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, "
            "tipo, numero, inicio, coleta_inicio, ultima_presenca, coleta_ultima, primeiro_critico) "
            "VALUES (?, ?, ?, 1, ?, ?, ?, '2026-09-01', 1, '2026-09-01', 1, ?)"
        )
        self.conn.executemany(episodio, [
            ("2026-08-03", "2026-12-18", 1, "X", "percentual_baixo", 1, "2026-09-10"),
            ("2026-08-03", "2026-12-18", 1, "X", "faltas_3semanas", 1, "2026-09-10"),  # mesmo dia: vale este
            ("2026-08-03", "2026-12-18", 1, "X", "percentual_baixo", 2, "2026-10-01"),
            ("2026-08-03", "2026-12-18", 2, "", "faltas_4dias", 1, "2026-09-05"),  # do curso: fora
            ("2026-08-03", "2026-12-18", 2, "Y", "percentual_baixo", 1, None),  # nunca critico: fora
            ("2026-02-23", "2026-07-10", 2, "Y", "percentual_baixo", 1, "2026-03-01"),  # outro semestre
        ])
        self.assertEqual(gec.carregar_criticos_disciplina(self.conn.cursor(), self.semestre),
                         {((1, 1), "X"): ("faltas_3semanas", date(2026, 9, 10))})

    def test_grava_trajetorias_e_totais(self) -> None:
        indicador = {
            "par": (1, 1), "nivel": "S", "ingressante": False, "auxilio": False, "saiu": False,
            "risco_tipo": "percentual_baixo", "risco_data": REFERENCIA, "risco_semana": 6,
            "antes": (10, 5), "retorno": (10, 1, "voltou"), "total_contatos": 0, "primeiro": None,
            "dias_ate_contato": None, "ultimo": None, "contato_retorno": (0, 0, None), "desde_contato": (0, 0),
            "manteve": (10, 4), "trajetoria": "voltou_recaiu",
        }
        disciplina = {"par": (1, 1), "codigo": "X", "risco_tipo": "percentual_baixo", "risco_data": REFERENCIA,
                      "retorno": (10, 1), "manteve": (10, 4), "trajetoria": "voltou_recaiu"}
        cur = self.conn.cursor()
        execucao = gec.gravar_indicadores(cur, self.semestre, CORTE, 2, [indicador], [disciplina],
                                          [(1, "", None, 2), (1, "X", "Calculo", 1)])
        self.assertEqual(
            tuple(cur.execute("SELECT manteve_aulas, manteve_faltas, trajetoria FROM acompanhamento_alunos").fetchone()),
            (10, 4, "voltou_recaiu"),
        )
        self.assertEqual(
            [tuple(r) for r in cur.execute(
                "SELECT execucao_id, codigo_disciplina, risco_data, retorno_aulas, manteve_faltas, trajetoria "
                "FROM acompanhamento_disciplinas"
            )],
            [(execucao, "X", "2026-09-07", 10, 4, "voltou_recaiu")],
        )
        self.assertEqual(
            [tuple(r) for r in cur.execute(
                "SELECT codigo_disciplina, disciplina, total_alunos FROM acompanhamento_totais ORDER BY codigo_disciplina"
            )],
            [("", None, 2), ("X", "Calculo", 1)],
        )
        # Regerar troca tudo (as tabelas novas tambem).
        gec.gravar_indicadores(cur, self.semestre, CORTE, 2, [indicador], [], [])
        self.assertEqual(cur.execute("SELECT COUNT(*) FROM acompanhamento_disciplinas").fetchone()[0], 0)
        self.assertEqual(cur.execute("SELECT COUNT(*) FROM acompanhamento_totais").fetchone()[0], 0)


if __name__ == "__main__":
    unittest.main()
