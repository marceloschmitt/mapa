"""Conexao SQLite compartilhada pelos scripts Python do MAPA.

Le DB_PATH do .env (padrao: data/mapa.db) e aplica config/schema.sql.
"""

from __future__ import annotations

import sqlite3
from pathlib import Path
from typing import Any

from paths import ARQUIVO_ENV, ARQUIVO_SCHEMA, ROOT, garantir_diretorios

_ENV_CACHE: dict[str, str] | None = None
_CONN: sqlite3.Connection | None = None


def carregar_env(caminho: Path | None = None) -> dict[str, str]:
    """Carrega variaveis do arquivo .env."""
    global _ENV_CACHE
    if _ENV_CACHE is not None and caminho is None:
        return _ENV_CACHE

    arquivo = caminho or ARQUIVO_ENV
    vars_env: dict[str, str] = {}

    if arquivo.is_file():
        for linha in arquivo.read_text(encoding="utf-8").splitlines():
            linha = linha.strip()
            if linha == "" or linha.startswith("#") or "=" not in linha:
                continue
            chave, valor = linha.split("=", 1)
            vars_env[chave.strip()] = valor.strip()

    if caminho is None:
        _ENV_CACHE = vars_env

    return vars_env


def env(chave: str, padrao: str = "") -> str:
    """Retorna variavel do .env ou do sistema."""
    import os

    valor = carregar_env().get(chave, "")
    if valor != "":
        return valor

    sistema = os.environ.get(chave, "")
    if sistema != "":
        return sistema

    return padrao


def caminho_banco() -> Path:
    """Resolve o caminho do arquivo SQLite."""
    garantir_diretorios()
    relativo = env("DB_PATH", "data/mapa.db")
    caminho = Path(relativo)
    if not caminho.is_absolute():
        caminho = ROOT / caminho
    caminho.parent.mkdir(parents=True, exist_ok=True)
    return caminho


def conectar(forcar_novo: bool = False) -> sqlite3.Connection:
    """Abre (ou reutiliza) conexao SQLite com row_factory dict-like."""
    global _CONN

    if _CONN is not None and not forcar_novo:
        return _CONN

    _CONN = sqlite3.connect(str(caminho_banco()))
    _CONN.row_factory = sqlite3.Row
    _CONN.execute("PRAGMA foreign_keys = ON")
    garantir_schema(_CONN)
    return _CONN


CURSO_PLACEHOLDER = "Curso nao informado"


def nome_curso_valido(nome: str | None) -> str | None:
    """Normaliza nome de curso; None se vazio ou placeholder legado."""
    texto = (nome or "").strip()
    if texto == "" or texto.casefold() == CURSO_PLACEHOLDER.casefold():
        return None
    return texto


def _ensure_column(conn: sqlite3.Connection, tabela: str, coluna: str, definicao: str) -> None:
    """Adiciona coluna se ainda nao existir (bancos ja criados)."""
    rows = conn.execute(f"PRAGMA table_info({tabela})").fetchall()
    nomes = {str(r["name"] if isinstance(r, sqlite3.Row) else r[1]) for r in rows}
    if coluna in nomes:
        return
    conn.execute(f"ALTER TABLE {tabela} ADD COLUMN {coluna} {definicao}")


def _curso_id_obrigatorio(conn: sqlite3.Connection, tabela: str) -> bool:
    """True se a DDL ainda exige curso_id NOT NULL."""
    row = conn.execute(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
        (tabela,),
    ).fetchone()
    if row is None:
        return False
    ddl = str(row["sql"] if isinstance(row, sqlite3.Row) else row[0] or "")
    return "curso_id INTEGER NOT NULL" in ddl.replace("\n", " ")


def _migrar_grade_curso_nullable(conn: sqlite3.Connection) -> None:
    """Permite curso_id NULL em grade/aulas e remove o curso placeholder."""
    precisa_grade = _curso_id_obrigatorio(conn, "disciplina_grade")
    precisa_aulas = _curso_id_obrigatorio(conn, "disciplina_aulas")
    if precisa_grade or precisa_aulas:
        conn.execute("PRAGMA foreign_keys = OFF")
        try:
            if precisa_grade:
                cols_grade = {
                    str(r["name"] if isinstance(r, sqlite3.Row) else r[1])
                    for r in conn.execute("PRAGMA table_info(disciplina_grade)").fetchall()
                }
                tem_datas = "datas_aula" in cols_grade
                conn.execute(
                    """
                    CREATE TABLE disciplina_grade_new (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        codigo_disciplina TEXT NOT NULL,
                        disciplina TEXT NOT NULL,
                        curso_id INTEGER,
                        dias_semana TEXT NOT NULL DEFAULT '',
                        semestre_oferta TEXT,
                        turno_turma TEXT,
                        """
                    + ("datas_aula TEXT NOT NULL DEFAULT ''," if tem_datas else "")
                    + """
                        FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
                        UNIQUE (codigo_disciplina, curso_id)
                    )
                    """
                )
                if tem_datas:
                    conn.execute(
                        """
                        INSERT INTO disciplina_grade_new (
                            id, codigo_disciplina, disciplina, curso_id,
                            dias_semana, semestre_oferta, turno_turma, datas_aula
                        )
                        SELECT id, codigo_disciplina, disciplina, curso_id,
                               dias_semana, semestre_oferta, turno_turma,
                               COALESCE(datas_aula, '')
                        FROM disciplina_grade
                        """
                    )
                else:
                    conn.execute(
                        """
                        INSERT INTO disciplina_grade_new (
                            id, codigo_disciplina, disciplina, curso_id,
                            dias_semana, semestre_oferta, turno_turma
                        )
                        SELECT id, codigo_disciplina, disciplina, curso_id,
                               dias_semana, semestre_oferta, turno_turma
                        FROM disciplina_grade
                        """
                    )
                conn.execute("DROP TABLE disciplina_grade")
                conn.execute(
                    "ALTER TABLE disciplina_grade_new RENAME TO disciplina_grade"
                )
                conn.execute(
                    """
                    CREATE INDEX IF NOT EXISTS idx_disciplina_grade_codigo
                        ON disciplina_grade(codigo_disciplina)
                    """
                )
            if precisa_aulas:
                conn.executescript(
                    """
                    CREATE TABLE disciplina_aulas_new (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        codigo_disciplina TEXT NOT NULL,
                        curso_id INTEGER,
                        data_aula TEXT NOT NULL,
                        FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
                        UNIQUE (codigo_disciplina, curso_id, data_aula)
                    );
                    INSERT INTO disciplina_aulas_new (
                        id, codigo_disciplina, curso_id, data_aula
                    )
                    SELECT id, codigo_disciplina, curso_id, data_aula
                    FROM disciplina_aulas;
                    DROP TABLE disciplina_aulas;
                    ALTER TABLE disciplina_aulas_new RENAME TO disciplina_aulas;
                    CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_data
                        ON disciplina_aulas(data_aula);
                    CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_disciplina
                        ON disciplina_aulas(codigo_disciplina, curso_id);
                    """
                )
        finally:
            conn.execute("PRAGMA foreign_keys = ON")

    conn.execute(
        """
        CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_grade_sem_curso
            ON disciplina_grade(codigo_disciplina) WHERE curso_id IS NULL
        """
    )
    conn.execute(
        """
        CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_aulas_sem_curso
            ON disciplina_aulas(codigo_disciplina, data_aula) WHERE curso_id IS NULL
        """
    )

    placeholders = conn.execute(
        """
        SELECT id FROM cursos
        WHERE LOWER(TRIM(nome_curso)) = LOWER(?)
        """,
        (CURSO_PLACEHOLDER,),
    ).fetchall()
    ids = [
        int(row["id"] if isinstance(row, sqlite3.Row) else row[0])
        for row in placeholders
    ]
    if not ids:
        return

    for curso_id in ids:
        conn.execute(
            "UPDATE disciplina_grade SET curso_id = NULL WHERE curso_id = ?",
            (curso_id,),
        )
        conn.execute(
            "UPDATE disciplina_aulas SET curso_id = NULL WHERE curso_id = ?",
            (curso_id,),
        )
        conn.execute("DELETE FROM cursos WHERE id = ?", (curso_id,))


def _migrar_datas_aula_csv(conn: sqlite3.Connection) -> None:
    """Copia datas_aula (CSV legado) para disciplina_aulas, se ainda vazio."""
    cols = {
        str(r["name"] if isinstance(r, sqlite3.Row) else r[1])
        for r in conn.execute("PRAGMA table_info(disciplina_grade)").fetchall()
    }
    if "datas_aula" not in cols:
        return

    total = conn.execute("SELECT COUNT(*) FROM disciplina_aulas").fetchone()[0]
    if int(total) > 0:
        return

    rows = conn.execute(
        """
        SELECT codigo_disciplina, curso_id, datas_aula
        FROM disciplina_grade
        WHERE datas_aula IS NOT NULL AND TRIM(datas_aula) != ''
        """
    ).fetchall()
    if not rows:
        return

    pares: list[tuple[str, int, str]] = []
    for row in rows:
        codigo = str(row["codigo_disciplina"] if isinstance(row, sqlite3.Row) else row[0])
        curso_id = int(row["curso_id"] if isinstance(row, sqlite3.Row) else row[1])
        bruto = str(row["datas_aula"] if isinstance(row, sqlite3.Row) else row[2])
        for parte in bruto.split(","):
            data = parte.strip()
            if len(data) == 10 and data[4] == "-" and data[7] == "-":
                pares.append((codigo, curso_id, data))

    if pares:
        conn.executemany(
            """
            INSERT OR IGNORE INTO disciplina_aulas
                (codigo_disciplina, curso_id, data_aula)
            VALUES (?, ?, ?)
            """,
            pares,
        )


CHAVE_CONTATOS_MIGRADOS = "contatos_aluno_migrado"

# Mesmo SQL de Database::migrarContatosAluno (PHP): quem abrir o banco primeiro copia.
SQL_COPIAR_CONTATOS = (
    """
    INSERT OR IGNORE INTO contatos_aluno (
        aluno_id, curso_id, data_contato, canal, origem, registrado_em, alarme_email_id
    )
    SELECT aluno_id, curso_id, substr(enviado_em, 1, 10), 'email_automatico', 'automatico',
           enviado_em, id
    FROM alarme_emails
    """,
    """
    INSERT INTO contatos_aluno (
        aluno_id, curso_id, data_contato, canal, origem, registrado_em, registrado_por
    )
    SELECT aluno_id, curso_id, substr(visualizado_em, 1, 10),
           COALESCE(NULLIF(TRIM(contato_tipo), ''), 'nao_informado'), 'migrado',
           MIN(visualizado_em), visualizado_por
    FROM alarmes
    WHERE visualizado = 1
      AND visualizado_em IS NOT NULL
      AND COALESCE(contato_tipo, '') <> 'email_automatico'
    GROUP BY aluno_id, curso_id, substr(visualizado_em, 1, 10),
             COALESCE(NULLIF(TRIM(contato_tipo), ''), 'nao_informado'), visualizado_por
    """,
)


def _migrar_contatos_aluno(conn: sqlite3.Connection) -> None:
    """Copia uma vez os contatos ja registrados (e-mails enviados e alarmes tratados)."""
    feito = conn.execute(
        "SELECT 1 FROM configuracoes WHERE chave = ?", (CHAVE_CONTATOS_MIGRADOS,)
    ).fetchone()
    if feito is not None:
        return
    for sql in SQL_COPIAR_CONTATOS:
        conn.execute(sql)
    conn.execute(
        "INSERT INTO configuracoes (chave, valor, descricao) VALUES (?, '1', ?)",
        (CHAVE_CONTATOS_MIGRADOS, "Contatos antigos copiados para contatos_aluno"),
    )


CHAVE_VINCULOS_COM_CHAVE = "contato_alarmes_chave_preenchida"

# Mesmo SQL de Database::preencherChaveContatoAlarmes (PHP): quem abrir o banco primeiro preenche.
SQL_PREENCHER_CHAVE_VINCULOS = """
    UPDATE contato_alarmes
    SET aluno_id = (SELECT a.aluno_id FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
        curso_id = (SELECT a.curso_id FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
        codigo_disciplina = (SELECT a.codigo_disciplina FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
        tipo = (SELECT a.tipo FROM alarmes a WHERE a.id = contato_alarmes.alarme_id)
    WHERE tipo IS NULL
      AND EXISTS (SELECT 1 FROM alarmes a WHERE a.id = contato_alarmes.alarme_id)
"""


def _garantir_chave_contato_alarmes(conn: sqlite3.Connection) -> None:
    """Colunas e indice da chave do alarme em contato_alarmes; preenche uma vez os vinculos antigos.

    A linha de alarmes some quando a coleta e regenerada; com a chave gravada no
    vinculo, a acao continua ligada ao alarme (episodios, lista de resolvidas).
    """
    existe = conn.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'contato_alarmes'"
    ).fetchone()
    if existe is None:
        return
    _ensure_column(conn, "contato_alarmes", "aluno_id", "INTEGER")
    _ensure_column(conn, "contato_alarmes", "curso_id", "INTEGER")
    _ensure_column(conn, "contato_alarmes", "codigo_disciplina", "TEXT")
    _ensure_column(conn, "contato_alarmes", "tipo", "TEXT")
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_contato_alarmes_chave "
        "ON contato_alarmes(aluno_id, curso_id, codigo_disciplina, tipo)"
    )
    feito = conn.execute(
        "SELECT 1 FROM configuracoes WHERE chave = ?", (CHAVE_VINCULOS_COM_CHAVE,)
    ).fetchone()
    if feito is not None:
        return
    conn.execute(SQL_PREENCHER_CHAVE_VINCULOS)
    conn.execute(
        "INSERT INTO configuracoes (chave, valor, descricao) VALUES (?, '1', ?)",
        (CHAVE_VINCULOS_COM_CHAVE, "Chave do alarme copiada para os vinculos antigos de contato_alarmes"),
    )


def _descartar_efeito_contatos_antigo(conn: sqlite3.Connection) -> None:
    """Analise no formato de janelas fixas (efeito_contatos_alunos): apaga para gerar de novo."""
    antiga = conn.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'efeito_contatos_alunos'"
    ).fetchone()
    if antiga is None:
        return
    conn.execute("DELETE FROM efeito_contatos_execucoes")
    conn.execute("DROP TABLE efeito_contatos_alunos")


def garantir_schema(conexao: sqlite3.Connection | None = None) -> None:
    """Executa config/schema.sql e migracoes leves de colunas."""
    conn = conexao or conectar()
    if not ARQUIVO_SCHEMA.is_file():
        return

    sql = ARQUIVO_SCHEMA.read_text(encoding="utf-8")
    conn.executescript(sql)
    _ensure_column(conn, "disciplina_grade", "semestre_oferta", "TEXT")
    # Coluna legada: mantida se existir; novas instalações não a criam.
    _ensure_column(conn, "disciplina_grade", "datas_aula", "TEXT NOT NULL DEFAULT ''")
    _ensure_column(conn, "cursos", "curso_nivel", "TEXT")
    _ensure_column(conn, "coletas", "status", "TEXT")
    _ensure_column(conn, "frequencia_curso", "data_inicio_aulas", "TEXT")
    _ensure_column(conn, "frequencia_curso", "frequencia_desde", "TEXT")
    _ensure_column(conn, "perda_vaga_candidatos", "matriculado_periodo_atual", "INTEGER NOT NULL DEFAULT 0")
    _ensure_column(conn, "perda_vaga_candidatos", "status_periodo_atual", "TEXT")
    _ensure_column(conn, "passe_livre_disciplina", "situacao", "TEXT")
    _ensure_column(conn, "passe_livre_disciplina", "data_trancamento", "TEXT")
    _ensure_column(conn, "frequencia_disciplina", "situacao", "TEXT")
    _ensure_column(conn, "frequencia_disciplina", "data_trancamento", "TEXT")
    _ensure_column(conn, "frequencia_disciplina", "id_turma", "INTEGER")
    _ensure_column(conn, "alarmes", "id_turma", "INTEGER")
    _ensure_column(conn, "alarmes", "email_enviado_em", "TEXT")
    _ensure_column(conn, "alarmes", "fechamento", "TEXT")
    _ensure_column(conn, "aluno_cursos", "modalidade_ingresso", "TEXT")
    _ensure_column(conn, "efeito_contatos_series", "alarme_tipo", "TEXT")
    _ensure_column(conn, "efeito_contatos_series", "dias_ate_contato", "INTEGER")
    _ensure_column(conn, "efeito_contatos_series", "ingressante", "INTEGER NOT NULL DEFAULT 0")
    _ensure_column(conn, "efeito_contatos_series", "auxilio", "INTEGER NOT NULL DEFAULT 0")
    _ensure_column(conn, "efeito_contatos_execucoes", "intervalo_segundo", "INTEGER NOT NULL DEFAULT 7")
    _ensure_column(conn, "efeito_contatos_execucoes", "intervalo_equipe", "INTEGER NOT NULL DEFAULT 3")
    _ensure_column(conn, "efeito_contatos_series", "falou", "INTEGER")
    _ensure_column(conn, "acompanhamento_alunos", "manteve_aulas", "INTEGER NOT NULL DEFAULT 0")
    _ensure_column(conn, "acompanhamento_alunos", "manteve_faltas", "INTEGER NOT NULL DEFAULT 0")
    _ensure_column(conn, "acompanhamento_alunos", "trajetoria", "TEXT")
    _ensure_column(conn, "referencia_historica_alunos", "trajetoria", "TEXT")
    conn.execute(
        "CREATE INDEX IF NOT EXISTS idx_frequencia_disciplina_turma "
        "ON frequencia_disciplina(coleta_id, id_turma)"
    )
    _descartar_efeito_contatos_antigo(conn)
    _migrar_contatos_aluno(conn)
    _garantir_chave_contato_alarmes(conn)
    _migrar_datas_aula_csv(conn)
    _migrar_grade_curso_nullable(conn)
    # Tabelas descontinuadas: removidas de bancos antigos.
    conn.execute("DROP TABLE IF EXISTS disciplina_carga_horaria")
    conn.execute("DROP TABLE IF EXISTS efeito_contatos_eventos")
    conn.commit()


def fechar() -> None:
    """Fecha a conexao global."""
    global _CONN
    if _CONN is not None:
        _CONN.close()
        _CONN = None


def nome_disciplina_conhecido(
    cursor: Any,
    codigo: str,
    curso_id: int | None = None,
) -> str:
    """Nome da disciplina pelo codigo: grade (preferindo o curso) ou frequencia anterior.

    Trancamentos que so aparecem em ausencias_especiais chegam da API sem nome.
    """
    codigo = str(codigo or "").strip()
    if codigo == "":
        return ""

    row = cursor.execute(
        """
        SELECT disciplina FROM disciplina_grade
        WHERE codigo_disciplina = ? AND TRIM(disciplina) != ''
        ORDER BY curso_id = ? DESC
        LIMIT 1
        """,
        (codigo, curso_id if curso_id is not None else -1),
    ).fetchone()
    if row is None:
        row = cursor.execute(
            """
            SELECT disciplina FROM frequencia_disciplina
            WHERE codigo_disciplina = ? AND TRIM(disciplina) != ''
            ORDER BY coleta_id DESC
            LIMIT 1
            """,
            (codigo,),
        ).fetchone()
    return str(row[0]).strip() if row is not None else ""


def parsear_data_sql(texto: str | None) -> str | None:
    """Converte DD-MM-AAAA / DD/MM/AAAA para AAAA-MM-DD."""
    if texto is None:
        return None

    valor = str(texto).strip()
    if valor == "":
        return None

    for separador in ("-", "/"):
        partes = valor.split(separador)
        if len(partes) == 3 and len(partes[0]) == 2:
            dia, mes, ano = partes
            return f"{ano}-{mes}-{dia}"
        if len(partes) == 3 and len(partes[0]) == 4:
            return f"{partes[0]}-{partes[1]}-{partes[2]}"

    return None


def row_to_dict(row: Any) -> dict[str, Any]:
    """Converte sqlite3.Row em dict."""
    if row is None:
        return {}
    if isinstance(row, dict):
        return row
    return dict(row)
