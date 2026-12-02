-- Schema MAPA (SQLite) — usuarios + learning analytics

CREATE TABLE IF NOT EXISTS usuarios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    nome TEXT NOT NULL,
    email TEXT,
    cpf TEXT UNIQUE,
    senha_hash TEXT,
    auth_type TEXT NOT NULL DEFAULT 'local' CHECK (auth_type IN ('local', 'ldap')),
    perfil TEXT NOT NULL CHECK (perfil IN ('administrador', 'coordenador_curso', 'geral', 'professor')),
    ativo INTEGER NOT NULL DEFAULT 1,
    pode_assinar_passe_livre INTEGER NOT NULL DEFAULT 0,
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- status: em_andamento (pipeline rodando) | completa | falhou; NULL = coleta antiga ou
-- importacao manual fora do pipeline. O portal mostra so as completas (e as NULL).
CREATE TABLE IF NOT EXISTS coletas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    executada_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    data_inicial TEXT,
    data_final TEXT,
    data_referencia TEXT,
    total_alunos INTEGER NOT NULL DEFAULT 0,
    total_disciplinas INTEGER NOT NULL DEFAULT 0,
    total_faltas_dia INTEGER NOT NULL DEFAULT 0,
    origem TEXT,
    status TEXT
);

-- Rodadas do pipeline (executar_coleta.py), inclusive as que falharam antes de criar a coleta.
-- passo_falhou = script que parou a rodada; coleta_id = coleta criada nela, se chegou a criar.
CREATE TABLE IF NOT EXISTS coleta_execucoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    iniciada_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    terminada_em TEXT,
    status TEXT NOT NULL DEFAULT 'em_andamento' CHECK (status IN ('em_andamento', 'concluida', 'falhou')),
    passo_falhou TEXT,
    coleta_id INTEGER,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS alunos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    login TEXT NOT NULL,
    matricula TEXT NOT NULL,
    nome TEXT NOT NULL,
    nome_social TEXT,
    email TEXT,
    UNIQUE (login, matricula)
);

CREATE TABLE IF NOT EXISTS cursos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome_curso TEXT NOT NULL UNIQUE,
    curso_nivel TEXT
);

-- Ingresso do aluno no curso (ano/semestre, turma e modalidade/cota).
CREATE TABLE IF NOT EXISTS aluno_cursos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    ano_semestre_ingresso TEXT,
    turma_entrada TEXT,
    modalidade_ingresso TEXT,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (aluno_id, curso_id)
);

CREATE TABLE IF NOT EXISTS usuario_cursos (
    usuario_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    PRIMARY KEY (usuario_id, curso_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
);

-- E-mail institucional da coordenacao por curso (avisos automaticos ao staff).
CREATE TABLE IF NOT EXISTS curso_coordenacao (
    curso_id INTEGER PRIMARY KEY,
    email_coordenacao TEXT NOT NULL DEFAULT '',
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
);

-- Docentes vindos da consulta de matriculados (resposta_matriculas.json).
CREATE TABLE IF NOT EXISTS professores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cpf TEXT NOT NULL UNIQUE,
    nome TEXT NOT NULL,
    email TEXT
);

-- Vinculo N:N entre codigo da disciplina e professor.
CREATE TABLE IF NOT EXISTS disciplina_professores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    professor_id INTEGER NOT NULL,
    tipo_docente TEXT,
    FOREIGN KEY (professor_id) REFERENCES professores(id) ON DELETE CASCADE,
    UNIQUE (codigo_disciplina, professor_id)
);

CREATE INDEX IF NOT EXISTS idx_disciplina_professores_codigo
    ON disciplina_professores(codigo_disciplina);

-- Turmas do SIGAA (id_turma da API de matriculas). Uma disciplina pode ter varias.
CREATE TABLE IF NOT EXISTS turmas (
    id_turma INTEGER PRIMARY KEY,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    nome_turma TEXT NOT NULL DEFAULT '',
    turno_turma TEXT,
    dias_semana TEXT NOT NULL DEFAULT '',
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_turmas_codigo
    ON turmas(codigo_disciplina);

-- Datas efetivas de aula de cada turma (a partir de turno_turma, sem feriados).
CREATE TABLE IF NOT EXISTS turma_aulas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_turma INTEGER NOT NULL,
    data_aula TEXT NOT NULL,
    FOREIGN KEY (id_turma) REFERENCES turmas(id_turma) ON DELETE CASCADE,
    UNIQUE (id_turma, data_aula)
);

CREATE INDEX IF NOT EXISTS idx_turma_aulas_data
    ON turma_aulas(data_aula);

-- Professores de cada turma.
CREATE TABLE IF NOT EXISTS turma_professores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_turma INTEGER NOT NULL,
    professor_id INTEGER NOT NULL,
    tipo_docente TEXT,
    FOREIGN KEY (id_turma) REFERENCES turmas(id_turma) ON DELETE CASCADE,
    FOREIGN KEY (professor_id) REFERENCES professores(id) ON DELETE CASCADE,
    UNIQUE (id_turma, professor_id)
);

CREATE INDEX IF NOT EXISTS idx_turma_professores_professor
    ON turma_professores(professor_id);

-- Grade da disciplina (metadados; datas efetivas em disciplina_aulas).
-- curso_id NULL = disciplina sem curso no SIGAA (não inventar "Curso nao informado").
CREATE TABLE IF NOT EXISTS disciplina_grade (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    curso_id INTEGER,
    dias_semana TEXT NOT NULL DEFAULT '',
    semestre_oferta TEXT,
    turno_turma TEXT,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
    UNIQUE (codigo_disciplina, curso_id)
);

CREATE INDEX IF NOT EXISTS idx_disciplina_grade_codigo
    ON disciplina_grade(codigo_disciplina);

CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_grade_sem_curso
    ON disciplina_grade(codigo_disciplina) WHERE curso_id IS NULL;

-- Datas efetivas de aula por disciplina/curso (normalizado a partir de turno_turma).
CREATE TABLE IF NOT EXISTS disciplina_aulas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_disciplina TEXT NOT NULL,
    curso_id INTEGER,
    data_aula TEXT NOT NULL,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
    UNIQUE (codigo_disciplina, curso_id, data_aula)
);

CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_data
    ON disciplina_aulas(data_aula);

CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_disciplina
    ON disciplina_aulas(codigo_disciplina, curso_id);

CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_aulas_sem_curso
    ON disciplina_aulas(codigo_disciplina, data_aula) WHERE curso_id IS NULL;

-- Historico de datas de chamada/registro observadas na API (ultima_aula_ministrada).
CREATE TABLE IF NOT EXISTS disciplina_chamadas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    curso_id INTEGER NOT NULL,
    data_chamada TEXT NOT NULL,
    coleta_id INTEGER NOT NULL,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    UNIQUE (codigo_disciplina, curso_id, data_chamada)
);

CREATE INDEX IF NOT EXISTS idx_disciplina_chamadas_data
    ON disciplina_chamadas(data_chamada);

-- Snapshot da ultima aula por disciplina na coleta (NULL = sem registro ainda).
CREATE TABLE IF NOT EXISTS disciplina_ultima_aula (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    curso_id INTEGER NOT NULL,
    data_ultima_aula TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, codigo_disciplina, curso_id)
);

CREATE INDEX IF NOT EXISTS idx_disciplina_ultima_aula_data
    ON disciplina_ultima_aula(data_ultima_aula);

-- Historico de datas de chamada por turma (maior ultima_aula_ministrada entre os alunos).
CREATE TABLE IF NOT EXISTS turma_chamadas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_turma INTEGER NOT NULL,
    data_chamada TEXT NOT NULL,
    coleta_id INTEGER NOT NULL,
    FOREIGN KEY (id_turma) REFERENCES turmas(id_turma) ON DELETE CASCADE,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    UNIQUE (id_turma, data_chamada)
);

-- Snapshot da ultima chamada por turma e curso na coleta (NULL = sem registro ainda).
-- A data e a da turma inteira; o curso so separa as linhas para filtro e relatorios.
CREATE TABLE IF NOT EXISTS turma_ultima_aula (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    id_turma INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    data_ultima_aula TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (id_turma) REFERENCES turmas(id_turma) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, id_turma, curso_id)
);

CREATE TABLE IF NOT EXISTS frequencia_disciplina (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    horarios INTEGER NOT NULL DEFAULT 0,
    ausencias INTEGER NOT NULL DEFAULT 0,
    presencas INTEGER NOT NULL DEFAULT 0,
    percentual_frequencia REAL,
    situacao TEXT,
    data_trancamento TEXT,
    -- Turma do aluno na disciplina (NULL = nao identificada na API de matriculas).
    id_turma INTEGER,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, aluno_id, curso_id, codigo_disciplina)
);

-- Frequencia agregada do aluno no curso (percentual_frequencia_total da API).
CREATE TABLE IF NOT EXISTS frequencia_curso (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    horarios INTEGER NOT NULL DEFAULT 0,
    ausencias INTEGER NOT NULL DEFAULT 0,
    presencas INTEGER NOT NULL DEFAULT 0,
    percentual_frequencia REAL,
    -- Dia a partir do qual aulas contam (matricula atrasada: dia seguinte ao fim; senao NULL).
    data_inicio_aulas TEXT,
    -- Integrados (anuais): inicio do ano letivo quando os numeros somam o ano
    -- inteiro (integrados_anual_AAAA.json); NULL = so o intervalo da coleta.
    frequencia_desde TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, aluno_id, curso_id)
);

CREATE TABLE IF NOT EXISTS faltas_dia (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL,
    data_falta TEXT NOT NULL,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, aluno_id, curso_id, codigo_disciplina, data_falta)
);

CREATE TABLE IF NOT EXISTS alarmes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL DEFAULT '',
    disciplina TEXT,
    tipo TEXT NOT NULL CHECK (tipo IN ('percentual_baixo', 'faltas_4dias', 'faltas_3semanas')),
    severidade TEXT NOT NULL DEFAULT 'alto' CHECK (severidade IN ('alto', 'critico')),
    mensagem TEXT NOT NULL,
    detalhe_json TEXT,
    gerado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    visualizado INTEGER NOT NULL DEFAULT 0,
    visualizado_em TEXT,
    visualizado_por INTEGER,
    contato_tipo TEXT CHECK (contato_tipo IS NULL OR contato_tipo IN ('email', 'email_automatico', 'whatsapp', 'telefone', 'presencial', 'assistencia')),
    -- Turma do aluno na disciplina (NULL = alarme do curso ou turma nao identificada).
    id_turma INTEGER,
    -- E-mail ao aluno (automatico ou forcado) ja incluiu este alarme; passa de coleta em
    -- coleta enquanto o alarme continuar, para o aluno nao receber o mesmo e-mail de novo.
    email_enviado_em TEXT,
    -- Como o caso foi encerrado (visualizado = 1): manual (tela) ou retorno (voltou a
    -- frequentar); NULL = encerrado ao registrar contato, como era antes.
    fechamento TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    FOREIGN KEY (visualizado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    UNIQUE (coleta_id, aluno_id, curso_id, codigo_disciplina, tipo)
);

CREATE INDEX IF NOT EXISTS idx_faltas_data ON faltas_dia(data_falta);
CREATE INDEX IF NOT EXISTS idx_freq_percentual ON frequencia_disciplina(percentual_frequencia);
CREATE INDEX IF NOT EXISTS idx_alarmes_visualizado ON alarmes(visualizado);
-- Sem ele, "coleta_id = ? AND visualizado = 0" usa o índice acima e percorre
-- os alarmes abertos de todas as coletas antigas.
CREATE INDEX IF NOT EXISTS idx_alarmes_coleta_visualizado ON alarmes(coleta_id, visualizado);

-- Configuracoes do sistema (ex.: LDAP). Valores sensiveis ficam no banco, nao no .env.
CREATE TABLE IF NOT EXISTS configuracoes (
    chave TEXT PRIMARY KEY,
    valor TEXT NOT NULL DEFAULT '',
    descricao TEXT,
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- Historico das regras de alarme (Configuracoes -> Alarmes): uma linha por gravacao, com a
-- configuracao inteira em JSON. A primeira gravacao registra antes a que estava em vigor
-- (observacao diz que a data de inicio dela e desconhecida).
CREATE TABLE IF NOT EXISTS alarme_config_historico (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    config_json TEXT NOT NULL,
    salvo_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    salvo_por INTEGER,
    observacao TEXT,
    FOREIGN KEY (salvo_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- Historico de e-mails automaticos por chamada em atraso.
CREATE TABLE IF NOT EXISTS chamada_emails (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_disciplina TEXT NOT NULL,
    disciplina TEXT NOT NULL,
    curso_id INTEGER NOT NULL,
    data_esperada TEXT NOT NULL,
    destinatarios TEXT NOT NULL,
    enviado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    coleta_id INTEGER,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE SET NULL,
    UNIQUE (codigo_disciplina, curso_id, data_esperada)
);

CREATE INDEX IF NOT EXISTS idx_chamada_emails_disciplina
    ON chamada_emails(codigo_disciplina, curso_id);

-- Historico de e-mails automaticos por chamada em atraso de uma turma.
CREATE TABLE IF NOT EXISTS turma_chamada_emails (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_turma INTEGER NOT NULL,
    data_esperada TEXT NOT NULL,
    destinatarios TEXT NOT NULL,
    enviado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    coleta_id INTEGER,
    FOREIGN KEY (id_turma) REFERENCES turmas(id_turma) ON DELETE CASCADE,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE SET NULL,
    UNIQUE (id_turma, data_esperada)
);

-- Historico de e-mails automaticos de alarmes criticos enviados aos alunos.
CREATE TABLE IF NOT EXISTS alarme_emails (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    destinatario TEXT NOT NULL,
    alarme_ids TEXT NOT NULL,
    enviado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    staff_avisado_em TEXT,
    staff_piloto_avisado_em TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, aluno_id, curso_id)
);

CREATE INDEX IF NOT EXISTS idx_alarme_emails_coleta
    ON alarme_emails(coleta_id);

CREATE INDEX IF NOT EXISTS idx_alarme_emails_aluno_enviado
    ON alarme_emails(aluno_id, enviado_em);

-- Contatos/ações com o aluno: registro permanente, fora da limpeza de coletas
-- (alarme_emails some em cascata com a coleta). Tipos (canal): email_automatico,
-- email (botão ou registrado), whatsapp, telefone, presencial, assistencia.
-- origem: manual, automatico ou migrado. data_contato = dia do contato.
-- coleta_id: coleta no momento da ação. alarme_email_id: log de envio, se houver.
-- Os alarmes cobertos pela ação ficam em contato_alarmes.
CREATE TABLE IF NOT EXISTS contatos_aluno (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    data_contato TEXT NOT NULL,
    canal TEXT NOT NULL CHECK (canal IN ('email', 'email_automatico', 'whatsapp', 'telefone', 'presencial', 'assistencia', 'nao_informado')),
    origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual', 'automatico', 'migrado')),
    conseguiu_falar INTEGER CHECK (conseguiu_falar IS NULL OR conseguiu_falar IN (0, 1)),
    motivo TEXT,
    observacao TEXT,
    codigo_disciplina TEXT,
    coleta_id INTEGER,
    registrado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    registrado_por INTEGER,
    alarme_email_id INTEGER UNIQUE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    FOREIGN KEY (registrado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_contatos_aluno_aluno
    ON contatos_aluno(aluno_id, curso_id, data_contato);

-- Alarmes cobertos por um contato/ação (snapshot histórico; alarme_id sem FK
-- porque alarmes podem sumir com a coleta). A chave do alarme (aluno_id, curso_id,
-- codigo_disciplina, tipo) é gravada junto: a linha de alarmes é apagada e recriada
-- quando a coleta é regenerada, e a ação continua ligada ao alarme pela chave.
-- O índice da chave é criado nas migrações (bancos antigos ganham as colunas depois).
CREATE TABLE IF NOT EXISTS contato_alarmes (
    contato_id INTEGER NOT NULL,
    alarme_id INTEGER NOT NULL,
    aluno_id INTEGER,
    curso_id INTEGER,
    codigo_disciplina TEXT,
    tipo TEXT,
    PRIMARY KEY (contato_id, alarme_id),
    FOREIGN KEY (contato_id) REFERENCES contatos_aluno(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_contato_alarmes_alarme
    ON contato_alarmes(alarme_id);

-- Episódios de alarme (python/gerar_episodios.py): a sequência de coletas completas
-- em que o mesmo alarme (aluno, curso, disciplina, tipo) aparece, no semestre
-- (semestre_inicio/semestre_fim = data_inicial/data_final das coletas).
-- Sumiu por menos de 14 dias e voltou = o mesmo episódio. Ficou 14 dias ou mais fora,
-- com pelo menos 3 aulas com chamada lançada nesse período e o aluno ainda cursando =
-- resolvido (fim = dia em que sumiu). Voltou depois de resolvido = novo episódio
-- (recaida = 1) e o anterior fica com recaiu = 1 (recaiu_em = dia em que voltou).
-- status: ativo (está na última coleta) | observacao (sumiu há menos de 14 dias, ou
-- ainda sem aulas para confirmar) | encerrado (ver desfecho). desfecho: resolvido,
-- trancou, saiu (aluno ou disciplina fora da coleta), regra_mudou (a regra do tipo foi
-- desligada ou alterada quando sumiu) ou fim_semestre. primeiro_critico = dia da 1a
-- coleta do episódio com severidade crítica. acoes_*: contatos ligados ao alarme no
-- episódio (automáticas = e-mail automático; equipe = todo o resto), recontados a cada
-- rodada porque contatos podem ser registrados com data retroativa.
CREATE TABLE IF NOT EXISTS alarme_episodios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    semestre_inicio TEXT NOT NULL DEFAULT '',
    semestre_fim TEXT NOT NULL DEFAULT '',
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL DEFAULT '',
    disciplina TEXT,
    tipo TEXT NOT NULL,
    id_turma INTEGER,
    numero INTEGER NOT NULL DEFAULT 1,
    inicio TEXT NOT NULL,
    coleta_inicio INTEGER NOT NULL,
    ultima_presenca TEXT NOT NULL,
    coleta_ultima INTEGER NOT NULL,
    severidade_max TEXT NOT NULL DEFAULT 'alto',
    primeiro_critico TEXT,
    status TEXT NOT NULL DEFAULT 'ativo' CHECK (status IN ('ativo', 'observacao', 'encerrado')),
    ausente_desde TEXT,
    coleta_ausente INTEGER,
    desfecho TEXT CHECK (desfecho IS NULL OR desfecho IN ('resolvido', 'trancou', 'saiu', 'regra_mudou', 'fim_semestre')),
    fim TEXT,
    recaida INTEGER NOT NULL DEFAULT 0,
    recaiu INTEGER NOT NULL DEFAULT 0,
    recaiu_em TEXT,
    aulas_ausente INTEGER NOT NULL DEFAULT 0,
    acoes_auto INTEGER NOT NULL DEFAULT 0,
    acoes_equipe INTEGER NOT NULL DEFAULT 0,
    primeira_acao TEXT,
    primeira_acao_equipe TEXT,
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, tipo, numero)
);

CREATE INDEX IF NOT EXISTS idx_alarme_episodios_semestre
    ON alarme_episodios(semestre_fim, semestre_inicio, status, desfecho);

CREATE INDEX IF NOT EXISTS idx_alarme_episodios_aluno
    ON alarme_episodios(aluno_id, curso_id, codigo_disciplina);

-- Historico de e-mails de aviso ao staff (max. 1 por destinatario a cada 7 dias).
CREATE TABLE IF NOT EXISTS staff_alarme_emails (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    destinatario TEXT NOT NULL,
    papel TEXT NOT NULL DEFAULT '',
    total_alunos INTEGER NOT NULL DEFAULT 0,
    enviado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_staff_alarme_emails_destinatario_enviado
    ON staff_alarme_emails(destinatario, enviado_em);

-- Log unificado de e-mails enviados (alunos, professores e demais usuários).
CREATE TABLE IF NOT EXISTS email_envios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL,
    nome TEXT NOT NULL DEFAULT '',
    assunto TEXT NOT NULL DEFAULT '',
    enviado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_email_envios_enviado
    ON email_envios(enviado_em DESC);

CREATE INDEX IF NOT EXISTS idx_email_envios_email
    ON email_envios(email);

-- Alunos com status TRANCADO / TRANC. AUTOMATICO no cadastro em massa (fora de alarmes).
CREATE TABLE IF NOT EXISTS alunos_trancados (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    login TEXT NOT NULL,
    matricula TEXT NOT NULL DEFAULT '',
    nome TEXT NOT NULL DEFAULT '',
    nome_social TEXT,
    email TEXT,
    nome_curso TEXT NOT NULL DEFAULT '',
    status_discente TEXT NOT NULL,
    ano_semestre_ingresso TEXT,
    turma_entrada TEXT,
    FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE (coleta_id, aluno_id, curso_id)
);

CREATE INDEX IF NOT EXISTS idx_alunos_trancados_coleta
    ON alunos_trancados(coleta_id);

CREATE INDEX IF NOT EXISTS idx_alunos_trancados_curso
    ON alunos_trancados(curso_id);

-- Marcacao manual de auxilio estudantil (Frequencia corrente); por login, fora da coleta.
CREATE TABLE IF NOT EXISTS alunos_auxilio_estudantil (
    login TEXT PRIMARY KEY,
    marcado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    marcado_por INTEGER,
    FOREIGN KEY (marcado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- Candidatos a perda de vaga (reprovacao em todas as disciplinas nos 2 semestres anteriores).
CREATE TABLE IF NOT EXISTS perda_vaga_execucoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    periodo_atual TEXT NOT NULL,
    semestre_a TEXT NOT NULL,
    semestre_b TEXT NOT NULL,
    total_candidatos INTEGER NOT NULL DEFAULT 0,
    executado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS perda_vaga_candidatos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    execucao_id INTEGER NOT NULL,
    aluno_id INTEGER,
    curso_id INTEGER,
    login TEXT NOT NULL,
    matricula TEXT NOT NULL DEFAULT '',
    nome TEXT NOT NULL DEFAULT '',
    nome_social TEXT,
    email TEXT,
    nome_curso TEXT NOT NULL DEFAULT '',
    matriculado_periodo_atual INTEGER NOT NULL DEFAULT 0,
    status_periodo_atual TEXT,
    FOREIGN KEY (execucao_id) REFERENCES perda_vaga_execucoes(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE SET NULL,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_perda_vaga_candidatos_execucao
    ON perda_vaga_candidatos(execucao_id);

CREATE INDEX IF NOT EXISTS idx_perda_vaga_candidatos_curso
    ON perda_vaga_candidatos(curso_id);

CREATE TABLE IF NOT EXISTS perda_vaga_reprovacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    candidato_id INTEGER NOT NULL,
    semestre TEXT NOT NULL,
    disciplina TEXT NOT NULL DEFAULT '',
    cod_disciplina TEXT NOT NULL DEFAULT '',
    id_disciplina INTEGER,
    causa TEXT NOT NULL DEFAULT '',
    FOREIGN KEY (candidato_id) REFERENCES perda_vaga_candidatos(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_perda_vaga_reprovacoes_candidato
    ON perda_vaga_reprovacoes(candidato_id);

-- Efeito dos contatos (manual, python/gerar_efeito_contatos.py): faltas semana a
-- semana em torno de uma data de referencia, para os alunos contatados e para um
-- grupo de comparacao (alarme critico ainda sem contato).
-- Um contato = um dia com algum contato (e-mail automatico ou registro na tela de alarmes).
-- janela_dias = semanas antes x depois comparadas na tela (multiplo de 7).
-- total_eventos = alunos/curso contatados.
CREATE TABLE IF NOT EXISTS efeito_contatos_execucoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER,
    data_inicio TEXT NOT NULL DEFAULT '',
    data_corte TEXT NOT NULL DEFAULT '',
    janela_dias INTEGER NOT NULL DEFAULT 14,
    -- Mediana de dias entre o 1o e o 2o contato: onde a comparacao do 2o contato e alinhada.
    intervalo_segundo INTEGER NOT NULL DEFAULT 7,
    -- Mediana de dias do alarme critico ao 1o contato da equipe: onde a comparacao e alinhada.
    intervalo_equipe INTEGER NOT NULL DEFAULT 3,
    min_aulas INTEGER NOT NULL DEFAULT 3,
    total_eventos INTEGER NOT NULL DEFAULT 0,
    executado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- Uma serie semanal por aluno/curso e referencia.
-- grupo 'contatado': data_referencia = dia do 1o contato (referencia 'primeiro') e,
-- com dois ou mais contatos, tambem do 2o (referencia 'segundo').
-- grupo 'comparacao': aluno com alarme critico ainda sem contato, data_referencia =
-- dia do primeiro alarme critico (referencia 'primeiro'); ou contatado uma vez que
-- ainda nao tinha o 2o contato, data_referencia = 1o contato + intervalo_segundo
-- (referencia 'segundo'). Com contato depois, a serie
-- para na ultima semana inteira antes dele.
-- canais: canais do dia da referencia, separados por virgula (vazio na comparacao).
-- So alunos com alarme critico real (tabela alarmes). Recortes da tela: alarme_tipo =
-- tipo do primeiro alarme critico; dias_ate_contato = do alarme a referencia (so
-- contatados; negativo = contatado antes do alarme critico); ingressante; auxilio.
CREATE TABLE IF NOT EXISTS efeito_contatos_series (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    execucao_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    grupo TEXT NOT NULL CHECK (grupo IN ('contatado', 'comparacao')),
    referencia TEXT NOT NULL CHECK (referencia IN ('primeiro', 'segundo')),
    data_referencia TEXT NOT NULL,
    total_contatos INTEGER NOT NULL DEFAULT 0,
    canais TEXT NOT NULL DEFAULT '',
    alarme_tipo TEXT,
    dias_ate_contato INTEGER,
    falou INTEGER,
    ingressante INTEGER NOT NULL DEFAULT 0,
    auxilio INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (execucao_id) REFERENCES efeito_contatos_execucoes(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_efeito_contatos_series_execucao
    ON efeito_contatos_series(execucao_id, referencia, curso_id);

-- Aulas e faltas da serie por semana relativa a referencia: -1 = 7 dias antes,
-- 1 = 7 dias depois (o dia da referencia nao entra). Semanas sem aula nao sao gravadas.
CREATE TABLE IF NOT EXISTS efeito_contatos_semanas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    serie_id INTEGER NOT NULL,
    semana INTEGER NOT NULL,
    aulas INTEGER NOT NULL,
    faltas INTEGER NOT NULL,
    FOREIGN KEY (serie_id) REFERENCES efeito_contatos_series(id) ON DELETE CASCADE,
    UNIQUE (serie_id, semana)
);

-- Acompanhamento dos alunos em risco (gerar_efeito_contatos.py), uma linha por
-- aluno/curso com risco pela regra de referencia (risco_referencia.py) ou com contato.
-- Tudo o que a tela de eficacia mostra sai daqui; a referencia "antes do MAPA" sai de
-- referencia_historica_alunos.
CREATE TABLE IF NOT EXISTS acompanhamento_execucoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    coleta_id INTEGER,
    periodo TEXT NOT NULL DEFAULT '',
    data_inicio TEXT NOT NULL,
    data_corte TEXT NOT NULL,
    total_alunos INTEGER NOT NULL DEFAULT 0,
    executado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- risco_*: primeiro alarme critico pela referencia (NULL = sem risco; so contatado).
-- retorno: presenca nas 2 semanas apos o risco: voltou, parcial, nao_voltou, sem_aulas;
-- NULL enquanto as 2 semanas nao couberem nos dados. contato_retorno: idem, apos o 1o
-- contato. desde_contato_*: do dia seguinte ao ultimo contato ate a data dos dados.
-- rep_falta / rematriculou: preenchidos no fechamento do semestre
-- (gerar_referencia_historica.py); NULL ate la.
-- manteve_*: presenca nas semanas 3 e 4 apos o risco. trajetoria (so com as 4 semanas
-- nos dados): voltou_manteve (75% ou mais nas duas janelas de 2 semanas), voltou_recaiu
-- (voltou nas semanas 1-2 e caiu nas 3-4), nao_voltou, sem_aulas; NULL ate la.
CREATE TABLE IF NOT EXISTS acompanhamento_alunos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    execucao_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    nivel TEXT,
    ingressante INTEGER NOT NULL DEFAULT 0,
    auxilio INTEGER NOT NULL DEFAULT 0,
    saiu INTEGER NOT NULL DEFAULT 0,
    risco_tipo TEXT,
    risco_data TEXT,
    risco_semana INTEGER,
    antes_aulas INTEGER NOT NULL DEFAULT 0,
    antes_faltas INTEGER NOT NULL DEFAULT 0,
    retorno_aulas INTEGER NOT NULL DEFAULT 0,
    retorno_faltas INTEGER NOT NULL DEFAULT 0,
    retorno TEXT,
    total_contatos INTEGER NOT NULL DEFAULT 0,
    primeiro_contato TEXT,
    primeiro_canal TEXT,
    dias_ate_contato INTEGER,
    ultimo_contato TEXT,
    ultimo_canal TEXT,
    ultimo_falou INTEGER,
    ultimo_motivo TEXT,
    contato_retorno_aulas INTEGER NOT NULL DEFAULT 0,
    contato_retorno_faltas INTEGER NOT NULL DEFAULT 0,
    contato_retorno TEXT,
    desde_contato_aulas INTEGER NOT NULL DEFAULT 0,
    desde_contato_faltas INTEGER NOT NULL DEFAULT 0,
    rep_falta INTEGER,
    rematriculou INTEGER,
    manteve_aulas INTEGER NOT NULL DEFAULT 0,
    manteve_faltas INTEGER NOT NULL DEFAULT 0,
    trajetoria TEXT,
    FOREIGN KEY (execucao_id) REFERENCES acompanhamento_execucoes(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_acompanhamento_alunos_execucao
    ON acompanhamento_alunos(execucao_id, curso_id);

-- A mesma trajetoria por disciplina: alunos com alarme critico na disciplina
-- (primeiro_critico dos episodios dela), presenca so nela nas semanas 1-2 e 3-4.
CREATE TABLE IF NOT EXISTS acompanhamento_disciplinas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    execucao_id INTEGER NOT NULL,
    aluno_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL,
    risco_tipo TEXT NOT NULL,
    risco_data TEXT NOT NULL,
    retorno_aulas INTEGER NOT NULL DEFAULT 0,
    retorno_faltas INTEGER NOT NULL DEFAULT 0,
    manteve_aulas INTEGER NOT NULL DEFAULT 0,
    manteve_faltas INTEGER NOT NULL DEFAULT 0,
    trajetoria TEXT,
    FOREIGN KEY (execucao_id) REFERENCES acompanhamento_execucoes(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_acompanhamento_disciplinas_execucao
    ON acompanhamento_disciplinas(execucao_id, curso_id, codigo_disciplina);

-- Alunos no semestre por curso (codigo_disciplina = '') e por disciplina do curso:
-- o denominador de "alarme critico por 100 alunos".
CREATE TABLE IF NOT EXISTS acompanhamento_totais (
    execucao_id INTEGER NOT NULL,
    curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL DEFAULT '',
    disciplina TEXT,
    total_alunos INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (execucao_id, curso_id, codigo_disciplina),
    FOREIGN KEY (execucao_id) REFERENCES acompanhamento_execucoes(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
);

-- Referencia historica (gerar_referencia_historica.py): um semestre fechado,
-- uma linha por aluno/curso com disciplinas semestrais, sem identificar o aluno.
-- Os alarmes sao os mesmos simulados pela regra de referencia; com_mapa = 1 nos
-- semestres em que houve contatos do MAPA. presenca_inicio = % de presenca nas 4
-- primeiras semanas. rematriculou = NULL quando o semestre seguinte ainda nao
-- tem matriculas. trajetoria: a mesma de acompanhamento_alunos (semanas 1-2 e 3-4).
-- Regerar um periodo apaga e regrava as linhas dele.
CREATE TABLE IF NOT EXISTS referencia_historica_alunos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    periodo TEXT NOT NULL,
    com_mapa INTEGER NOT NULL DEFAULT 0,
    curso_id INTEGER,
    nome_curso TEXT NOT NULL DEFAULT '',
    nivel TEXT,
    ingressante INTEGER NOT NULL DEFAULT 0,
    risco_tipo TEXT,
    risco_semana INTEGER,
    retorno TEXT,
    presenca_inicio REAL,
    rep_falta INTEGER NOT NULL DEFAULT 0,
    reprovou INTEGER NOT NULL DEFAULT 0,
    rematriculou INTEGER,
    concluiu INTEGER NOT NULL DEFAULT 0,
    trajetoria TEXT,
    gerado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_referencia_historica_periodo
    ON referencia_historica_alunos(periodo, risco_tipo);

-- Passe livre: percentual de frequencia do semestre anterior (carga manual).
-- Um aluno em dois cursos aparece em duas linhas.
CREATE TABLE IF NOT EXISTS passe_livre_aluno_curso (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    periodo TEXT NOT NULL,
    data_inicial TEXT NOT NULL DEFAULT '',
    data_final TEXT NOT NULL DEFAULT '',
    gerado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    aluno_id INTEGER,
    curso_id INTEGER,
    login TEXT NOT NULL,
    matricula TEXT NOT NULL DEFAULT '',
    nome TEXT NOT NULL DEFAULT '',
    nome_social TEXT,
    email TEXT,
    nome_curso TEXT NOT NULL DEFAULT '',
    frequencia REAL,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE SET NULL,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_passe_livre_aluno_curso_nome
    ON passe_livre_aluno_curso(nome);

CREATE INDEX IF NOT EXISTS idx_passe_livre_aluno_curso_periodo
    ON passe_livre_aluno_curso(periodo);

CREATE TABLE IF NOT EXISTS passe_livre_disciplina (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    aluno_curso_id INTEGER NOT NULL,
    codigo_disciplina TEXT NOT NULL DEFAULT '',
    disciplina TEXT NOT NULL DEFAULT '',
    frequencia REAL,
    situacao TEXT,
    data_trancamento TEXT,
    FOREIGN KEY (aluno_curso_id) REFERENCES passe_livre_aluno_curso(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_passe_livre_disciplina_aluno_curso
    ON passe_livre_disciplina(aluno_curso_id);

-- Log de acessos ao sistema (estatisticas de uso).
CREATE TABLE IF NOT EXISTS acessos_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER,
    username TEXT NOT NULL DEFAULT '',
    nome TEXT NOT NULL DEFAULT '',
    perfil TEXT NOT NULL DEFAULT '',
    tipo TEXT NOT NULL DEFAULT 'acesso' CHECK (tipo IN ('login', 'acesso', 'logout')),
    metodo TEXT NOT NULL DEFAULT 'GET',
    rota TEXT NOT NULL DEFAULT '',
    rota_rotulo TEXT NOT NULL DEFAULT '',
    ip TEXT NOT NULL DEFAULT '',
    user_agent TEXT NOT NULL DEFAULT '',
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_acessos_log_criado_em
    ON acessos_log(criado_em);

CREATE INDEX IF NOT EXISTS idx_acessos_log_usuario_criado
    ON acessos_log(usuario_id, criado_em);

CREATE INDEX IF NOT EXISTS idx_acessos_log_perfil_criado
    ON acessos_log(perfil, criado_em);

CREATE INDEX IF NOT EXISTS idx_acessos_log_rota_criado
    ON acessos_log(rota, criado_em);

-- Feriados cadastrados pelo administrador (excluidos da grade/chamadas).
CREATE TABLE IF NOT EXISTS feriados (
    data TEXT PRIMARY KEY,
    descricao TEXT NOT NULL DEFAULT '',
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_feriados_data
    ON feriados(data);

-- Atestados de passe livre assinados (numero sequencial unico no ano; data congelada).
CREATE TABLE IF NOT EXISTS passe_livre_atestados (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    passe_livre_aluno_curso_id INTEGER UNIQUE,
    numero INTEGER NOT NULL,
    ano INTEGER NOT NULL,
    data_documento TEXT NOT NULL,
    assinado_em TEXT NOT NULL,
    codigo_verificacao TEXT NOT NULL UNIQUE,
    usuario_id INTEGER,
    nome_aluno TEXT NOT NULL DEFAULT '',
    matricula TEXT NOT NULL DEFAULT '',
    nome_curso TEXT NOT NULL DEFAULT '',
    periodo TEXT NOT NULL DEFAULT '',
    frequencia_geral REAL,
    disciplinas_json TEXT NOT NULL DEFAULT '[]',
    UNIQUE (ano, numero),
    FOREIGN KEY (passe_livre_aluno_curso_id) REFERENCES passe_livre_aluno_curso(id) ON DELETE SET NULL,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_passe_livre_atestados_codigo
    ON passe_livre_atestados(codigo_verificacao);

