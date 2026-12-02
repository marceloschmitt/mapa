<?php
declare(strict_types=1);

namespace Mapa\Core;

use PDO;
use PDOException;

class Database
{
    /** @var PDO|null */
    private static $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $dbPath = Env::get('DB_PATH', 'data/mapa.db');

        $directory = dirname($dbPath);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        try {
            self::$connection = new PDO('sqlite:' . $dbPath);
        } catch (PDOException $exception) {
            throw new PDOException(
                'Não foi possível conectar ao SQLite: ' . $exception->getMessage(),
                (int)$exception->getCode(),
                $exception
            );
        }

        self::$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$connection->exec('PRAGMA foreign_keys = ON');
        // Espera até 60s se outro processo (Apache/coleta) estiver com o banco.
        self::$connection->exec('PRAGMA busy_timeout = 60000');

        self::migrate();

        return self::$connection;
    }

    private static function migrate(): void
    {
        $schemaPath = 'config/schema.sql';
        if (!is_file($schemaPath)) {
            return;
        }

        $sql = file_get_contents($schemaPath);
        if ($sql === false || trim($sql) === '') {
            return;
        }

        $lines = preg_split('/\R/', $sql) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (strpos($trimmed, '--') === 0) {
                continue;
            }
            $cleaned[] = $line;
        }

        $statements = array_filter(
            array_map('trim', explode(';', implode("\n", $cleaned))),
            static function (string $statement): bool {
                return $statement !== '';
            }
        );

        foreach ($statements as $statement) {
            self::$connection->exec($statement);
        }

        self::ensureColumn('alunos', 'nome_social', 'TEXT');
        self::migrateUsuariosTable();
        self::ensureColumn('usuarios', 'auth_type', "TEXT NOT NULL DEFAULT 'local'");
        self::ensureColumn('usuarios', 'cpf', 'TEXT');
        self::ensureColumn('usuarios', 'pode_assinar_passe_livre', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('alarmes', 'contato_tipo', 'TEXT');
        self::ensureColumn('alarme_emails', 'staff_avisado_em', 'TEXT');
        self::ensureColumn('alarme_emails', 'staff_piloto_avisado_em', 'TEXT');
        self::ensureColumn('disciplina_grade', 'semestre_oferta', 'TEXT');
        // Coluna legada datas_aula (CSV): mantida em bancos antigos; novas usam disciplina_aulas.
        self::ensureColumn('disciplina_grade', 'datas_aula', "TEXT NOT NULL DEFAULT ''");
        self::ensureColumn('cursos', 'curso_nivel', 'TEXT');
        self::ensureColumn('coletas', 'status', 'TEXT');
        self::ensureColumn('professores', 'email', 'TEXT');
        self::ensureColumn('frequencia_curso', 'data_inicio_aulas', 'TEXT');
        self::ensureColumn('frequencia_curso', 'frequencia_desde', 'TEXT');
        self::ensureColumn('perda_vaga_candidatos', 'matriculado_periodo_atual', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('perda_vaga_candidatos', 'status_periodo_atual', 'TEXT');
        self::ensureColumn('passe_livre_atestados', 'frequencia_geral', 'REAL');
        self::ensureColumn('passe_livre_atestados', 'disciplinas_json', "TEXT NOT NULL DEFAULT '[]'");
        self::ensureColumn('passe_livre_disciplina', 'situacao', 'TEXT');
        self::ensureColumn('passe_livre_disciplina', 'data_trancamento', 'TEXT');
        self::ensureColumn('frequencia_disciplina', 'situacao', 'TEXT');
        self::ensureColumn('frequencia_disciplina', 'data_trancamento', 'TEXT');
        self::ensureColumn('frequencia_disciplina', 'id_turma', 'INTEGER');
        self::ensureColumn('efeito_contatos_series', 'alarme_tipo', 'TEXT');
        self::ensureColumn('efeito_contatos_series', 'dias_ate_contato', 'INTEGER');
        self::ensureColumn('efeito_contatos_series', 'ingressante', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('efeito_contatos_series', 'auxilio', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('efeito_contatos_execucoes', 'intervalo_segundo', 'INTEGER NOT NULL DEFAULT 7');
        self::ensureColumn('efeito_contatos_execucoes', 'intervalo_equipe', 'INTEGER NOT NULL DEFAULT 3');
        self::ensureColumn('efeito_contatos_series', 'falou', 'INTEGER');
        self::ensureColumn('contatos_aluno', 'coleta_id', 'INTEGER');
        self::$connection->exec(
            'CREATE TABLE IF NOT EXISTS contato_alarmes (
                contato_id INTEGER NOT NULL,
                alarme_id INTEGER NOT NULL,
                aluno_id INTEGER,
                curso_id INTEGER,
                codigo_disciplina TEXT,
                tipo TEXT,
                PRIMARY KEY (contato_id, alarme_id),
                FOREIGN KEY (contato_id) REFERENCES contatos_aluno(id) ON DELETE CASCADE
             )'
        );
        self::$connection->exec(
            'CREATE INDEX IF NOT EXISTS idx_contato_alarmes_alarme
             ON contato_alarmes(alarme_id)'
        );
        // Chave do alarme no vínculo (a linha de alarmes some quando a coleta é regenerada).
        self::ensureColumn('contato_alarmes', 'aluno_id', 'INTEGER');
        self::ensureColumn('contato_alarmes', 'curso_id', 'INTEGER');
        self::ensureColumn('contato_alarmes', 'codigo_disciplina', 'TEXT');
        self::ensureColumn('contato_alarmes', 'tipo', 'TEXT');
        self::$connection->exec(
            'CREATE INDEX IF NOT EXISTS idx_contato_alarmes_chave
             ON contato_alarmes(aluno_id, curso_id, codigo_disciplina, tipo)'
        );
        self::ensureColumn('acompanhamento_alunos', 'manteve_aulas', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('acompanhamento_alunos', 'manteve_faltas', 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn('acompanhamento_alunos', 'trajetoria', 'TEXT');
        self::ensureColumn('referencia_historica_alunos', 'trajetoria', 'TEXT');
        self::$connection->exec(
            'CREATE INDEX IF NOT EXISTS idx_frequencia_disciplina_turma
             ON frequencia_disciplina(coleta_id, id_turma)'
        );
        self::descartarEfeitoContatosAntigo();
        self::migrarPasseLivreAtestadosEstrutura();
        self::removerPasseLivrePeriodoAtual();
        self::migrarDatasAulaCsvParaTabela();
        self::migrarGradeCursoNullable();
        // Tabelas descontinuadas: removidas de bancos antigos.
        self::$connection->exec('DROP TABLE IF EXISTS disciplina_carga_horaria');
        self::$connection->exec('DROP TABLE IF EXISTS efeito_contatos_eventos');
        self::seedAdminIfEmpty();
        self::migrateLdapConfigFromEnv();
        self::migrateApiConfigFromEnv();
        self::migrateEmailConfigDefaults();
        self::migrateAlarmesContatoEmailAutomatico();
        // Depois da reconstrucao acima, que recria alarmes sem estas colunas.
        self::ensureColumn('alarmes', 'id_turma', 'INTEGER');
        self::ensureColumn('alarmes', 'email_enviado_em', 'TEXT');
        self::ensureColumn('alarmes', 'fechamento', 'TEXT');
        self::ensureColumn('aluno_cursos', 'modalidade_ingresso', 'TEXT');
        self::migrarContatosAluno();
        self::migrarContatoAlarmesDeEmails();
        self::preencherChaveContatoAlarmes();
        self::migrarAlarmesSemVisualizado();
    }

    /**
     * Copia uma vez a chave do alarme (aluno, curso, disciplina, tipo) para os
     * vínculos antigos de contato_alarmes, enquanto a linha de alarmes ainda
     * existe. Mesmo SQL de python/db.py: quem abrir o banco primeiro preenche.
     */
    private static function preencherChaveContatoAlarmes(): void
    {
        $chave = 'contato_alarmes_chave_preenchida';
        $feito = self::$connection->prepare('SELECT 1 FROM configuracoes WHERE chave = :chave');
        $feito->execute(['chave' => $chave]);
        if ($feito->fetchColumn() !== false) {
            return;
        }

        self::$connection->exec(
            'UPDATE contato_alarmes
             SET aluno_id = (SELECT a.aluno_id FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
                 curso_id = (SELECT a.curso_id FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
                 codigo_disciplina = (SELECT a.codigo_disciplina FROM alarmes a WHERE a.id = contato_alarmes.alarme_id),
                 tipo = (SELECT a.tipo FROM alarmes a WHERE a.id = contato_alarmes.alarme_id)
             WHERE tipo IS NULL
               AND EXISTS (SELECT 1 FROM alarmes a WHERE a.id = contato_alarmes.alarme_id)'
        );
        $marca = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao) VALUES (:chave, \'1\', :descricao)'
        );
        $marca->execute([
            'chave' => $chave,
            'descricao' => 'Chave do alarme copiada para os vínculos antigos de contato_alarmes',
        ]);
    }

    /**
     * Tratado deixa de depender de visualizado/encerrar.
     * O fechamento usual era o e-mail automático (visualizado=1 + contato_tipo
     * email*): copia isso para email_enviado_em. Encerrar manual sem e-mail/contato
     * deixa de contar como tratado (a coluna visualizado é ignorada na tela).
     */
    private static function migrarAlarmesSemVisualizado(): void
    {
        $chave = 'alarmes_sem_visualizado';
        $feito = self::$connection->prepare('SELECT 1 FROM configuracoes WHERE chave = :chave');
        $feito->execute(['chave' => $chave]);
        if ($feito->fetchColumn() !== false) {
            return;
        }

        // Pode tocar muitas linhas (historico de coletas); so preenche e-mail faltante.
        self::$connection->exec(
            "UPDATE alarmes
             SET email_enviado_em = COALESCE(email_enviado_em, visualizado_em)
             WHERE email_enviado_em IS NULL
               AND contato_tipo IN ('email_automatico', 'email')
               AND visualizado_em IS NOT NULL"
        );

        $ins = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao) VALUES (:chave, \'1\', :descricao)'
        );
        $ins->execute([
            'chave' => $chave,
            'descricao' => 'Alarmes: tratado por e-mail/contato; visualizado/encerrar ignorados',
        ]);
    }

    /**
     * Copia uma vez os contatos ja registrados para contatos_aluno: e-mails
     * enviados (alarme_emails) e alarmes tratados na tela. Mesmo SQL de
     * python/db.py: quem abrir o banco primeiro copia.
     */
    private static function migrarContatosAluno(): void
    {
        $chave = 'contatos_aluno_migrado';
        $feito = self::$connection->prepare('SELECT 1 FROM configuracoes WHERE chave = :chave');
        $feito->execute(['chave' => $chave]);
        if ($feito->fetchColumn() !== false) {
            return;
        }

        self::$connection->exec(
            "INSERT OR IGNORE INTO contatos_aluno (
                aluno_id, curso_id, data_contato, canal, origem, registrado_em, alarme_email_id
             )
             SELECT aluno_id, curso_id, substr(enviado_em, 1, 10), 'email_automatico', 'automatico',
                    enviado_em, id
             FROM alarme_emails"
        );
        self::$connection->exec(
            "INSERT INTO contatos_aluno (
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
                      COALESCE(NULLIF(TRIM(contato_tipo), ''), 'nao_informado'), visualizado_por"
        );
        $marca = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao) VALUES (:chave, \'1\', :descricao)'
        );
        $marca->execute(['chave' => $chave, 'descricao' => 'Contatos antigos copiados para contatos_aluno']);
    }

    /**
     * Expande alarme_emails.alarme_ids em contato_alarmes para contatos já
     * ligados por alarme_email_id (e preenche coleta_id quando vazio).
     */
    private static function migrarContatoAlarmesDeEmails(): void
    {
        $chave = 'contato_alarmes_de_emails_migrado';
        $feito = self::$connection->prepare('SELECT 1 FROM configuracoes WHERE chave = :chave');
        $feito->execute(['chave' => $chave]);
        if ($feito->fetchColumn() !== false) {
            return;
        }

        self::$connection->exec(
            'UPDATE contatos_aluno
             SET coleta_id = (
                    SELECT ae.coleta_id FROM alarme_emails ae
                    WHERE ae.id = contatos_aluno.alarme_email_id
                 )
             WHERE alarme_email_id IS NOT NULL
               AND (coleta_id IS NULL OR coleta_id = 0)'
        );

        $linhas = self::$connection->query(
            'SELECT c.id AS contato_id, ae.alarme_ids
             FROM contatos_aluno c
             INNER JOIN alarme_emails ae ON ae.id = c.alarme_email_id
             WHERE ae.alarme_ids IS NOT NULL AND TRIM(ae.alarme_ids) <> \'\''
        );
        $insert = self::$connection->prepare(
            'INSERT OR IGNORE INTO contato_alarmes (contato_id, alarme_id, aluno_id, curso_id, codigo_disciplina, tipo)
             SELECT :contato_id, :alarme_id, a.aluno_id, a.curso_id, a.codigo_disciplina, a.tipo
             FROM (SELECT 1) AS um
             LEFT JOIN alarmes a ON a.id = :alarme_busca'
        );
        foreach ($linhas as $row) {
            $contatoId = (int)$row['contato_id'];
            foreach (preg_split('/\s*,\s*/', trim((string)$row['alarme_ids'])) as $idRaw) {
                $alarmeId = (int)$idRaw;
                if ($alarmeId <= 0) {
                    continue;
                }
                $insert->execute([
                    'contato_id' => $contatoId,
                    'alarme_id' => $alarmeId,
                    'alarme_busca' => $alarmeId,
                ]);
            }
        }

        $marca = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao) VALUES (:chave, \'1\', :descricao)'
        );
        $marca->execute([
            'chave' => $chave,
            'descricao' => 'alarme_ids de e-mails copiados para contato_alarmes',
        ]);
    }

    /**
     * Garante chaves LDAP na tabela configuracoes.
     * Valores legados no .env (LDAP_*) sao copiados uma vez se a chave estiver vazia.
     */
    private static function migrateLdapConfigFromEnv(): void
    {
        $map = [
            'ldap_host' => ['env' => 'LDAP_HOST', 'default' => '', 'descricao' => 'Endereço do servidor LDAP'],
            'ldap_base_dn' => ['env' => 'LDAP_BASE_DN', 'default' => '', 'descricao' => 'Base DN para busca de usuários'],
            'ldap_bind_dn' => ['env' => 'LDAP_BIND_DN', 'default' => '', 'descricao' => 'DN para bind administrativo (opcional)'],
            'ldap_bind_password' => ['env' => 'LDAP_BIND_PASSWORD', 'default' => '', 'descricao' => 'Senha do bind administrativo LDAP'],
            'ldap_user_attribute' => [
                'env' => 'LDAP_USER_ATTRIBUTE',
                'default' => 'sAMAccountName',
                'descricao' => 'Atributo usado para buscar usuários',
            ],
        ];

        $select = self::$connection->prepare(
            'SELECT valor FROM configuracoes WHERE chave = :chave LIMIT 1'
        );
        $upsert = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao, atualizado_em)
             VALUES (:chave, :valor, :descricao, datetime(\'now\', \'localtime\'))
             ON CONFLICT(chave) DO UPDATE SET
                valor = excluded.valor,
                descricao = COALESCE(excluded.descricao, configuracoes.descricao),
                atualizado_em = datetime(\'now\', \'localtime\')
             WHERE TRIM(configuracoes.valor) = \'\''
        );

        foreach ($map as $chave => $meta) {
            $select->execute(['chave' => $chave]);
            $atual = $select->fetchColumn();
            $existe = $atual !== false;
            $atual = $existe ? trim((string)$atual) : '';

            if ($existe && $atual !== '') {
                continue;
            }

            $valor = trim(Env::get($meta['env'], ''));
            if ($valor === '') {
                $valor = $meta['default'];
            }

            if (!$existe || $atual === '') {
                $upsert->execute([
                    'chave' => $chave,
                    'valor' => $valor,
                    'descricao' => $meta['descricao'],
                ]);
            }
        }
    }

    /**
     * Garante chaves da API na tabela configuracoes (vazias ou com o padrao).
     * Os API_* do .env nao sao copiados: valem por cima do banco na leitura.
     */
    private static function migrateApiConfigFromEnv(): void
    {
        $map = [
            'api_oauth_url' => [
                'env' => 'API_OAUTH_URL',
                'default' => '',
                'descricao' => 'URL OAuth token da API SIGAA',
            ],
            'api_client_id' => [
                'env' => 'API_CLIENT_ID',
                'default' => '',
                'descricao' => 'Client ID OAuth da API SIGAA',
            ],
            'api_client_secret' => [
                'env' => 'API_CLIENT_SECRET',
                'default' => '',
                'descricao' => 'Client Secret OAuth da API SIGAA',
            ],
            'api_url_matriculados' => [
                'env' => 'API_URL_MATRICULADOS',
                'default' => '',
                'descricao' => 'URL da consulta de matriculados',
            ],
            'api_url_alunos' => [
                'env' => 'API_URL_ALUNOS',
                'default' => '',
                'descricao' => 'URL da consulta de alunos (use {login})',
            ],
            'api_url_alunos_massa_cadastro' => [
                'env' => 'API_URL_ALUNOS_MASSA_CADASTRO',
                'default' => '',
                'descricao' => 'URL do cadastro de alunos em massa',
            ],
            'api_url_alunos_massa_intervalo' => [
                'env' => 'API_URL_ALUNOS_MASSA_INTERVALO',
                'default' => '',
                'descricao' => 'URL da frequência em massa por intervalo (use {data_inicial} e {data_final})',
            ],
            'api_verify_ssl' => [
                'env' => 'API_VERIFY_SSL',
                'default' => 'false',
                'descricao' => 'Verificar certificado SSL nas consultas Python',
            ],
        ];

        $select = self::$connection->prepare(
            'SELECT valor FROM configuracoes WHERE chave = :chave LIMIT 1'
        );
        $upsert = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao, atualizado_em)
             VALUES (:chave, :valor, :descricao, datetime(\'now\', \'localtime\'))
             ON CONFLICT(chave) DO UPDATE SET
                valor = excluded.valor,
                descricao = COALESCE(excluded.descricao, configuracoes.descricao),
                atualizado_em = datetime(\'now\', \'localtime\')
             WHERE TRIM(configuracoes.valor) = \'\''
        );

        foreach ($map as $chave => $meta) {
            $select->execute(['chave' => $chave]);
            $atual = $select->fetchColumn();
            $existe = $atual !== false;
            $atual = $existe ? trim((string)$atual) : '';

            if ($existe && $atual !== '') {
                continue;
            }

            // O .env não é mais copiado para o banco: ConfigRepository::apiDoEnv() e
            // api_auth.carregar_config_api() o leem direto (o secret não vai para o SQLite).
            $valor = $meta['default'];

            // Fallback: monta oauth a partir de API_BASE_URL legado.
            if ($chave === 'api_oauth_url' && $valor === '') {
                $base = rtrim(trim(Env::get('API_BASE_URL', '')), '/');
                if ($base !== '') {
                    $valor = $base . '/oauth/token';
                }
            }

            if (!$existe || $atual === '') {
                $upsert->execute([
                    'chave' => $chave,
                    'valor' => $valor,
                    'descricao' => $meta['descricao'],
                ]);
            }
        }
    }

    /** Garante chaves padrao do servidor de e-mail. */
    private static function migrateEmailConfigDefaults(): void
    {
        $defaults = [
            'email_enabled' => ['false', 'Enviar e-mails automaticos de chamadas'],
            'email_alarmes_enabled' => ['false', 'Enviar e-mails automaticos de alarmes criticos (legado)'],
            'email_alarmes_alunos_enabled' => ['false', 'Enviar e-mails automaticos de alarmes criticos aos alunos'],
            'email_alarmes_staff_enabled' => ['false', 'Enviar avisos de alarmes a professores e coordenadores'],
            'email_host' => ['', 'Host SMTP'],
            'email_port' => ['587', 'Porta SMTP'],
            'email_encryption' => ['tls', 'Criptografia SMTP (tls, ssl ou none)'],
            'email_username' => ['', 'Usuario SMTP'],
            'email_password' => ['', 'Senha SMTP'],
            'email_from_address' => ['', 'Remetente (From)'],
            'email_from_name' => ['MAPA', 'Nome do remetente'],
        ];

        $select = self::$connection->prepare(
            'SELECT valor FROM configuracoes WHERE chave = :chave LIMIT 1'
        );
        $insert = self::$connection->prepare(
            'INSERT INTO configuracoes (chave, valor, descricao, atualizado_em)
             VALUES (:chave, :valor, :descricao, datetime(\'now\', \'localtime\'))'
        );

        foreach ($defaults as $chave => $meta) {
            $select->execute(['chave' => $chave]);
            if ($select->fetchColumn() !== false) {
                continue;
            }
            $insert->execute([
                'chave' => $chave,
                'valor' => $meta[0],
                'descricao' => $meta[1],
            ]);
        }
    }

    /** Permite contato_tipo email_automatico na tabela alarmes (CHECK legado). */
    private static function migrateAlarmesContatoEmailAutomatico(): void
    {
        $row = self::$connection->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'alarmes'"
        )->fetch();

        if ($row === false || empty($row['sql'])) {
            return;
        }

        $ddl = (string)$row['sql'];
        if (strpos($ddl, 'email_automatico') !== false) {
            return;
        }

        self::$connection->exec('PRAGMA foreign_keys = OFF');
        self::$connection->exec('BEGIN');

        self::$connection->exec(
            "CREATE TABLE alarmes_new (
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
                FOREIGN KEY (coleta_id) REFERENCES coletas(id) ON DELETE CASCADE,
                FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
                FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
                FOREIGN KEY (visualizado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
                UNIQUE (coleta_id, aluno_id, curso_id, codigo_disciplina, tipo)
            )"
        );

        self::$connection->exec(
            'INSERT INTO alarmes_new (
                id, coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina,
                tipo, severidade, mensagem, detalhe_json, gerado_em,
                visualizado, visualizado_em, visualizado_por, contato_tipo
             )
             SELECT
                id, coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina,
                tipo, severidade, mensagem, detalhe_json, gerado_em,
                visualizado, visualizado_em, visualizado_por, contato_tipo
             FROM alarmes'
        );

        self::$connection->exec('DROP TABLE alarmes');
        self::$connection->exec('ALTER TABLE alarmes_new RENAME TO alarmes');
        self::$connection->exec(
            'CREATE INDEX IF NOT EXISTS idx_alarmes_visualizado ON alarmes(visualizado)'
        );
        self::$connection->exec(
            'CREATE INDEX IF NOT EXISTS idx_alarmes_coleta_visualizado ON alarmes(coleta_id, visualizado)'
        );
        self::$connection->exec('COMMIT');
        self::$connection->exec('PRAGMA foreign_keys = ON');
    }

    private static function ensureColumn(string $table, string $column, string $definition): void
    {
        $statement = self::$connection->query('PRAGMA table_info(' . $table . ')');
        $columns = $statement->fetchAll();
        foreach ($columns as $info) {
            if (($info['name'] ?? '') === $column) {
                return;
            }
        }

        self::$connection->exec(
            'ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition
        );
    }

    /** Análise no formato de janelas fixas (efeito_contatos_alunos): apaga para gerar de novo. */
    private static function descartarEfeitoContatosAntigo(): void
    {
        $antiga = self::$connection->query(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'efeito_contatos_alunos'"
        )->fetchColumn();
        if ($antiga === false) {
            return;
        }

        self::$connection->exec('DELETE FROM efeito_contatos_execucoes');
        self::$connection->exec('DROP TABLE efeito_contatos_alunos');
    }

    /**
     * Permite curso_id NULL em disciplina_grade/disciplina_aulas e remove o
     * placeholder "Curso nao informado".
     */
    private static function migrarGradeCursoNullable(): void
    {
        $precisaGrade = self::colunaCursoIdObrigatoria('disciplina_grade');
        $precisaAulas = self::colunaCursoIdObrigatoria('disciplina_aulas');

        if ($precisaGrade || $precisaAulas) {
            self::$connection->exec('PRAGMA foreign_keys = OFF');
            self::$connection->exec('BEGIN');
            try {
                if ($precisaGrade) {
                    $temDatas = false;
                    foreach (self::$connection->query('PRAGMA table_info(disciplina_grade)')->fetchAll() as $info) {
                        if (($info['name'] ?? '') === 'datas_aula') {
                            $temDatas = true;
                            break;
                        }
                    }
                    self::$connection->exec(
                        'CREATE TABLE disciplina_grade_new (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            codigo_disciplina TEXT NOT NULL,
                            disciplina TEXT NOT NULL,
                            curso_id INTEGER,
                            dias_semana TEXT NOT NULL DEFAULT \'\',
                            semestre_oferta TEXT,
                            turno_turma TEXT'
                        . ($temDatas ? ', datas_aula TEXT NOT NULL DEFAULT \'\'' : '')
                        . ',
                            FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
                            UNIQUE (codigo_disciplina, curso_id)
                        )'
                    );
                    if ($temDatas) {
                        self::$connection->exec(
                            'INSERT INTO disciplina_grade_new (
                                id, codigo_disciplina, disciplina, curso_id,
                                dias_semana, semestre_oferta, turno_turma, datas_aula
                             )
                             SELECT id, codigo_disciplina, disciplina, curso_id,
                                    dias_semana, semestre_oferta, turno_turma,
                                    COALESCE(datas_aula, \'\')
                             FROM disciplina_grade'
                        );
                    } else {
                        self::$connection->exec(
                            'INSERT INTO disciplina_grade_new (
                                id, codigo_disciplina, disciplina, curso_id,
                                dias_semana, semestre_oferta, turno_turma
                             )
                             SELECT id, codigo_disciplina, disciplina, curso_id,
                                    dias_semana, semestre_oferta, turno_turma
                             FROM disciplina_grade'
                        );
                    }
                    self::$connection->exec('DROP TABLE disciplina_grade');
                    self::$connection->exec('ALTER TABLE disciplina_grade_new RENAME TO disciplina_grade');
                    self::$connection->exec(
                        'CREATE INDEX IF NOT EXISTS idx_disciplina_grade_codigo
                         ON disciplina_grade(codigo_disciplina)'
                    );
                }

                if ($precisaAulas) {
                    self::$connection->exec(
                        'CREATE TABLE disciplina_aulas_new (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            codigo_disciplina TEXT NOT NULL,
                            curso_id INTEGER,
                            data_aula TEXT NOT NULL,
                            FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL,
                            UNIQUE (codigo_disciplina, curso_id, data_aula)
                        )'
                    );
                    self::$connection->exec(
                        'INSERT INTO disciplina_aulas_new (id, codigo_disciplina, curso_id, data_aula)
                         SELECT id, codigo_disciplina, curso_id, data_aula FROM disciplina_aulas'
                    );
                    self::$connection->exec('DROP TABLE disciplina_aulas');
                    self::$connection->exec('ALTER TABLE disciplina_aulas_new RENAME TO disciplina_aulas');
                    self::$connection->exec(
                        'CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_data
                         ON disciplina_aulas(data_aula)'
                    );
                    self::$connection->exec(
                        'CREATE INDEX IF NOT EXISTS idx_disciplina_aulas_disciplina
                         ON disciplina_aulas(codigo_disciplina, curso_id)'
                    );
                }

                self::$connection->exec('COMMIT');
            } catch (\Throwable $e) {
                self::$connection->exec('ROLLBACK');
                self::$connection->exec('PRAGMA foreign_keys = ON');
                throw $e;
            }
            self::$connection->exec('PRAGMA foreign_keys = ON');
        }

        self::$connection->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_grade_sem_curso
             ON disciplina_grade(codigo_disciplina) WHERE curso_id IS NULL'
        );
        self::$connection->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_disciplina_aulas_sem_curso
             ON disciplina_aulas(codigo_disciplina, data_aula) WHERE curso_id IS NULL'
        );

        $placeholders = self::$connection->query(
            "SELECT id FROM cursos WHERE LOWER(TRIM(nome_curso)) = LOWER('Curso nao informado')"
        )->fetchAll();
        foreach ($placeholders as $row) {
            $cursoId = (int)$row['id'];
            self::$connection->prepare(
                'UPDATE disciplina_grade SET curso_id = NULL WHERE curso_id = ?'
            )->execute([$cursoId]);
            self::$connection->prepare(
                'UPDATE disciplina_aulas SET curso_id = NULL WHERE curso_id = ?'
            )->execute([$cursoId]);
            self::$connection->prepare('DELETE FROM cursos WHERE id = ?')->execute([$cursoId]);
        }
    }

    private static function colunaCursoIdObrigatoria(string $tabela): bool
    {
        $row = self::$connection->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . self::$connection->quote($tabela)
        )->fetch();
        if ($row === false || empty($row['sql'])) {
            return false;
        }

        return str_contains(str_replace("\n", ' ', (string)$row['sql']), 'curso_id INTEGER NOT NULL');
    }

    /** Migra CSV legado disciplina_grade.datas_aula → disciplina_aulas (uma vez). */
    private static function migrarDatasAulaCsvParaTabela(): void
    {
        $cols = self::$connection->query('PRAGMA table_info(disciplina_grade)')->fetchAll();
        $temCsv = false;
        foreach ($cols as $info) {
            if (($info['name'] ?? '') === 'datas_aula') {
                $temCsv = true;
                break;
            }
        }
        if (!$temCsv) {
            return;
        }

        $total = (int)self::$connection->query('SELECT COUNT(*) FROM disciplina_aulas')->fetchColumn();
        if ($total > 0) {
            return;
        }

        $rows = self::$connection->query(
            "SELECT codigo_disciplina, curso_id, datas_aula
             FROM disciplina_grade
             WHERE datas_aula IS NOT NULL AND TRIM(datas_aula) != ''"
        )->fetchAll();

        if ($rows === []) {
            return;
        }

        $insert = self::$connection->prepare(
            'INSERT OR IGNORE INTO disciplina_aulas (codigo_disciplina, curso_id, data_aula)
             VALUES (:codigo, :curso_id, :data_aula)'
        );

        foreach ($rows as $row) {
            $codigo = trim((string)($row['codigo_disciplina'] ?? ''));
            $cursoId = (int)($row['curso_id'] ?? 0);
            $bruto = trim((string)($row['datas_aula'] ?? ''));
            if ($codigo === '' || $cursoId <= 0 || $bruto === '') {
                continue;
            }
            foreach (explode(',', $bruto) as $parte) {
                $data = trim($parte);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) !== 1) {
                    continue;
                }
                $insert->execute([
                    'codigo' => $codigo,
                    'curso_id' => $cursoId,
                    'data_aula' => $data,
                ]);
            }
        }
    }

    /**
     * Recria passe_livre_atestados em bancos antigos:
     * - passe_livre_aluno_curso_id nullable + ON DELETE SET NULL (desvincular ao assinar novamente);
     * - numero único por ano (UNIQUE (ano, numero)), pois a numeração recomeça a cada ano.
     */
    private static function migrarPasseLivreAtestadosEstrutura(): void
    {
        $row = self::$connection->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'passe_livre_atestados'"
        )->fetch();
        if ($row === false || empty($row['sql'])) {
            return;
        }

        $ddl = (string)$row['sql'];
        $vinculoObrigatorio = stripos($ddl, 'passe_livre_aluno_curso_id INTEGER NOT NULL') !== false;
        $numeroUnicoGeral = preg_match('/\bnumero\s+INTEGER\s+NOT\s+NULL\s+UNIQUE\b/i', $ddl) === 1;
        if (!$vinculoObrigatorio && !$numeroUnicoGeral) {
            return;
        }

        self::$connection->exec('PRAGMA foreign_keys = OFF');
        self::$connection->exec('BEGIN');
        try {
            self::$connection->exec(
                'CREATE TABLE passe_livre_atestados_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    passe_livre_aluno_curso_id INTEGER UNIQUE,
                    numero INTEGER NOT NULL,
                    ano INTEGER NOT NULL,
                    data_documento TEXT NOT NULL,
                    assinado_em TEXT NOT NULL,
                    codigo_verificacao TEXT NOT NULL UNIQUE,
                    usuario_id INTEGER,
                    nome_aluno TEXT NOT NULL DEFAULT \'\',
                    matricula TEXT NOT NULL DEFAULT \'\',
                    nome_curso TEXT NOT NULL DEFAULT \'\',
                    periodo TEXT NOT NULL DEFAULT \'\',
                    frequencia_geral REAL,
                    disciplinas_json TEXT NOT NULL DEFAULT \'[]\',
                    UNIQUE (ano, numero),
                    FOREIGN KEY (passe_livre_aluno_curso_id)
                        REFERENCES passe_livre_aluno_curso(id) ON DELETE SET NULL,
                    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
                )'
            );

            self::$connection->exec(
                'INSERT INTO passe_livre_atestados_new (
                    id, passe_livre_aluno_curso_id, numero, ano, data_documento, assinado_em,
                    codigo_verificacao, usuario_id, nome_aluno, matricula, nome_curso, periodo,
                    frequencia_geral, disciplinas_json
                 )
                 SELECT id, passe_livre_aluno_curso_id, numero, ano, data_documento, assinado_em,
                        codigo_verificacao, usuario_id, nome_aluno, matricula, nome_curso, periodo,
                        frequencia_geral, COALESCE(disciplinas_json, \'[]\')
                 FROM passe_livre_atestados'
            );

            self::$connection->exec('DROP TABLE passe_livre_atestados');
            self::$connection->exec('ALTER TABLE passe_livre_atestados_new RENAME TO passe_livre_atestados');
            self::$connection->exec(
                'CREATE INDEX IF NOT EXISTS idx_passe_livre_atestados_codigo
                 ON passe_livre_atestados(codigo_verificacao)'
            );
            self::$connection->exec('COMMIT');
        } catch (\Throwable $e) {
            self::$connection->exec('ROLLBACK');
            self::$connection->exec('PRAGMA foreign_keys = ON');
            throw $e;
        }

        self::$connection->exec('PRAGMA foreign_keys = ON');
    }

    /**
     * Passe livre guarda só semestres anteriores. Remove a cópia do período atual
     * que a coleta gravava (sincronizar_passe_livre_semestre_atual.py, descontinuado);
     * linhas com atestado são preservadas.
     */
    private static function removerPasseLivrePeriodoAtual(): void
    {
        $filtro = "periodo = (SELECT TRIM(valor) FROM configuracoes WHERE chave = 'api_periodo_letivo')
                   AND id NOT IN (
                       SELECT passe_livre_aluno_curso_id FROM passe_livre_atestados
                       WHERE passe_livre_aluno_curso_id IS NOT NULL
                   )";
        $existe = self::$connection->query(
            'SELECT 1 FROM passe_livre_aluno_curso WHERE ' . $filtro . ' LIMIT 1'
        )->fetchColumn();
        if ($existe === false) {
            return;
        }

        self::$connection->exec('BEGIN');
        try {
            self::$connection->exec(
                'DELETE FROM passe_livre_disciplina WHERE aluno_curso_id IN (
                    SELECT id FROM passe_livre_aluno_curso WHERE ' . $filtro . '
                 )'
            );
            self::$connection->exec('DELETE FROM passe_livre_aluno_curso WHERE ' . $filtro);
            self::$connection->exec('COMMIT');
        } catch (\Throwable $e) {
            self::$connection->exec('ROLLBACK');
            throw $e;
        }
    }

    private static function migrateUsuariosTable(): void
    {
        $row = self::$connection->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'usuarios'"
        )->fetch();

        if ($row === false || empty($row['sql'])) {
            return;
        }

        $ddl = (string)$row['sql'];
        $precisaMigrar = strpos($ddl, 'coordenador_curso') === false
            || strpos($ddl, 'senha_hash') === false
            || strpos($ddl, 'auth_type') === false
            || strpos($ddl, "'professor'") === false;

        if (!$precisaMigrar) {
            return;
        }

        self::$connection->exec('PRAGMA foreign_keys = OFF');
        self::$connection->exec('BEGIN');

        self::$connection->exec(
            "CREATE TABLE usuarios_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                nome TEXT NOT NULL,
                email TEXT,
                cpf TEXT UNIQUE,
                senha_hash TEXT,
                auth_type TEXT NOT NULL DEFAULT 'local' CHECK (auth_type IN ('local', 'ldap')),
                perfil TEXT NOT NULL CHECK (perfil IN ('administrador', 'coordenador_curso', 'geral', 'professor')),
                ativo INTEGER NOT NULL DEFAULT 1,
                criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )"
        );

        $temSenha = strpos($ddl, 'senha_hash') !== false;
        $senhaExpr = $temSenha ? 'senha_hash' : 'NULL';
        $temAuth = strpos($ddl, 'auth_type') !== false;
        $authExpr = $temAuth ? "CASE WHEN auth_type IN ('local','ldap') THEN auth_type ELSE 'local' END" : "'local'";
        $temCpf = strpos($ddl, 'cpf') !== false;
        $cpfExpr = $temCpf ? 'cpf' : 'NULL';

        self::$connection->exec(
            "INSERT INTO usuarios_new (id, username, nome, email, cpf, senha_hash, auth_type, perfil, ativo, criado_em)
             SELECT id, username, nome, email, {$cpfExpr}, {$senhaExpr}, {$authExpr},
                    CASE
                        WHEN perfil IN ('cae', 'ciaape') THEN 'geral'
                        WHEN perfil IN ('administrador', 'coordenador_curso', 'geral', 'professor') THEN perfil
                        ELSE 'geral'
                    END,
                    ativo, criado_em
             FROM usuarios"
        );

        self::$connection->exec('DROP TABLE usuarios');
        self::$connection->exec('ALTER TABLE usuarios_new RENAME TO usuarios');
        self::$connection->exec('COMMIT');
        self::$connection->exec('PRAGMA foreign_keys = ON');
    }

    private static function seedAdminIfEmpty(): void
    {
        $count = (int)self::$connection->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
        if ($count > 0) {
            return;
        }

        // Admin inicial sem senha: a primeira visita pede definição em /setup.
        $statement = self::$connection->prepare(
            'INSERT INTO usuarios (username, nome, email, senha_hash, auth_type, perfil, ativo, criado_em)
             VALUES (:username, :nome, NULL, NULL, :auth_type, :perfil, 1, datetime(\'now\', \'localtime\'))'
        );
        $statement->execute([
            'username' => 'admin',
            'nome' => 'Administrador',
            'auth_type' => 'local',
            'perfil' => 'administrador',
        ]);
    }
}
