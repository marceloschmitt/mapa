# Banco de dados do MAPA

Documentação do SQLite usado pelo Monitor de Acompanhamento da Permanência Acadêmica.

| Item | Valor |
|------|--------|
| Arquivo | `data/mapa.db` |
| Schema | [`config/schema.sql`](../config/schema.sql) |
| Configuração | `DB_PATH` no `.env` (padrão: `data/mapa.db`) |
| Estrutura do projeto | [`estrutura.md`](estrutura.md) |

## Visão geral

- **SQLite** no desenvolvimento local (sem servidor de banco).
- **Python** grava (importação de frequência e geração de alarmes).
- **PHP** lê (portal, analytics e listagem de alarmes).
- **JSON** em `data/json/` permanece apenas como cache da coleta SIGAA.

```text
SIGAA API → Python (executar_coleta.py) → data/json/ + data/mapa.db
                                              ↓
                                         PHP (portal)
```

Pipeline completo (ordem e arquivos): [`python/README.md`](../python/README.md).

---

## Diagrama entidade-relacionamento

```mermaid
erDiagram
    usuarios ||--o{ alarmes : visualiza
    usuarios ||--o{ usuario_cursos : vincula
    cursos ||--o{ usuario_cursos : autorizado
    coletas ||--o{ frequencia_disciplina : contem
    coletas ||--o{ frequencia_curso : contem
    alunos ||--o{ frequencia_curso : possui
    cursos ||--o{ frequencia_curso : agrupa
    coletas ||--o{ faltas_dia : contem
    coletas ||--o{ alarmes : gera
    alunos ||--o{ frequencia_disciplina : possui
    alunos ||--o{ faltas_dia : possui
    alunos ||--o{ alarmes : dispara
    cursos ||--o{ frequencia_disciplina : agrupa
    cursos ||--o{ faltas_dia : agrupa
    cursos ||--o{ alarmes : agrupa
    professores ||--o{ disciplina_professores : leciona
    professores ||--o{ turma_professores : leciona
    turmas ||--o{ turma_professores : tem
    turmas ||--o{ turma_aulas : tem
    turmas ||--o{ turma_chamadas : registra
    turmas ||--o{ turma_ultima_aula : snapshot
    turmas |o--o{ frequencia_disciplina : cursa
    turmas |o--o{ alarmes : refere

    turmas {
        INTEGER id_turma PK
        TEXT codigo_disciplina
        TEXT disciplina
        TEXT nome_turma
        TEXT turno_turma
        TEXT dias_semana
    }
    turma_professores {
        INTEGER id PK
        INTEGER id_turma FK
        INTEGER professor_id FK
        TEXT tipo_docente
    }

    professores {
        INTEGER id PK
        TEXT cpf UK
        TEXT nome
        TEXT email
    }
    disciplina_professores {
        INTEGER id PK
        TEXT codigo_disciplina
        TEXT disciplina
        INTEGER professor_id FK
        TEXT tipo_docente
    }

    usuarios {
        INTEGER id PK
        TEXT username UK
        TEXT nome
        TEXT email
        TEXT cpf UK
        TEXT senha_hash
        TEXT auth_type
        TEXT perfil
        INTEGER ativo
        TEXT criado_em
    }

    usuario_cursos {
        INTEGER usuario_id PK
        INTEGER curso_id PK
    }

    coletas {
        INTEGER id PK
        TEXT executada_em
        TEXT data_inicial
        TEXT data_final
        TEXT data_referencia
        INTEGER total_alunos
        INTEGER total_disciplinas
        INTEGER total_faltas_dia
        TEXT origem
    }

    alunos {
        INTEGER id PK
        TEXT login
        TEXT matricula
        TEXT nome
        TEXT email
    }

    cursos {
        INTEGER id PK
        TEXT nome_curso UK
    }

    frequencia_disciplina {
        INTEGER id PK
        INTEGER coleta_id FK
        INTEGER aluno_id FK
        INTEGER curso_id FK
        TEXT codigo_disciplina
        TEXT disciplina
        INTEGER horarios
        INTEGER ausencias
        INTEGER presencas
        REAL percentual_frequencia
        INTEGER id_turma FK
    }

    frequencia_curso {
        INTEGER id PK
        INTEGER coleta_id FK
        INTEGER aluno_id FK
        INTEGER curso_id FK
        INTEGER horarios
        INTEGER ausencias
        INTEGER presencas
        REAL percentual_frequencia
        TEXT data_inicio_aulas
        TEXT frequencia_desde
    }

    faltas_dia {
        INTEGER id PK
        INTEGER coleta_id FK
        INTEGER aluno_id FK
        INTEGER curso_id FK
        TEXT codigo_disciplina
        TEXT data_falta
    }

    alarmes {
        INTEGER id PK
        INTEGER coleta_id FK
        INTEGER aluno_id FK
        INTEGER curso_id FK
        TEXT codigo_disciplina
        TEXT disciplina
        TEXT tipo
        TEXT severidade
        TEXT mensagem
        TEXT detalhe_json
        TEXT gerado_em
        INTEGER visualizado
        TEXT visualizado_em
        INTEGER visualizado_por FK
        INTEGER id_turma FK
    }
```

---

## Tabelas

### `usuarios`

Usuários do portal. Cada usuário escolhe autenticação **local** (hash no banco) ou **LDAP** (mesmo fluxo do EduCuidar).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `username` | TEXT | sim (UNIQUE) | Login do portal |
| `nome` | TEXT | sim | Nome de exibição |
| `email` | TEXT | não | E-mail |
| `cpf` | TEXT | não (UNIQUE) | CPF com 11 dígitos |
| `senha_hash` | TEXT | não | Hash bcrypt/argon (`password_hash`); só para `auth_type=local` |
| `auth_type` | TEXT | sim | `local` ou `ldap` (padrão `local`) |
| `perfil` | TEXT | sim | `administrador`, `coordenador_curso`, `geral` ou `professor` |
| `ativo` | INTEGER | sim | `1` ativo, `0` inativo (padrão `1`) |
| `criado_em` | TEXT | sim | Data/hora de criação (`datetime('now')`) |

Senhas locais **nunca** são gravadas em texto aberto — apenas `senha_hash`. Usuários LDAP não têm senha no MAPA.

**Perfis:**
- `administrador` — tudo, inclusive gestão de usuários e configuração LDAP
- `coordenador_curso` — alarmes apenas dos cursos em `usuario_cursos`
- `geral` — tudo exceto gestão de usuários
- `professor` — alarmes apenas das disciplinas vinculadas ao CPF em `professores` / `disciplina_professores`,
  e dentro delas só os alunos das **suas turmas** (`turma_professores`). Linha sem turma identificada
  (`id_turma` nulo) vale só pelo código. Professor ainda sem turmas importadas fica com o escopo por código.

---

### `configuracoes`

Chave/valor para parâmetros sensíveis do sistema (não ficam no `.env`).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `chave` | TEXT | sim (PK) | Identificador (ex.: `ldap_host`) |
| `valor` | TEXT | sim | Valor da configuração |
| `descricao` | TEXT | não | Texto descritivo |
| `atualizado_em` | TEXT | sim | Última alteração |

**Chaves LDAP** (tela `/configuracoes/ldap`, só administrador):

| Chave | Uso |
|-------|-----|
| `ldap_host` | Endereço do servidor (`ldap://…` / `ldaps://…`) |
| `ldap_base_dn` | Base DN da busca |
| `ldap_bind_dn` | DN do bind administrativo (opcional) |
| `ldap_bind_password` | Senha do bind (nunca exibida no formulário) |
| `ldap_user_attribute` | Atributo de login (`sAMAccountName`, `uid`, etc.) |

**Chave da frequência anual** (tela `/configuracoes/api`, só administrador):
`integrados_data_inicio` — início do ano letivo dos cursos integrados
(`DD-MM-AAAA`). Vazia, os integrados ficam só com o semestre. Ver
[Frequência anual dos integrados](#frequência-anual-dos-integrados).

**Chaves das regras de alarme** (tela `/configuracoes/alarmes`, só administrador).
Lidas pelo portal e por `python/gerar_alarmes.py` — sem elas valem os padrões da
coluna à direita:

| Chave | Uso | Padrão |
|-------|-----|--------|
| `alarme_frequencia_ativo` | Liga/desliga a regra de frequência | `true` |
| `alarme_frequencia_limite` | Frequência (%) que gera alarme | `75` |
| `alarme_frequencia_limite_critico` | Frequência (%) que torna o alarme `critico` | `50` |
| `alarme_frequencia_carencia_semanas` | Semanas de aula antes de alarmar | `3` |
| `alarme_frequencia_mensagem` | Texto do alerta (campos `{percentual}`, `{limite}`, `{limite_critico}`, `{ausencias}`, `{horarios}`, `{disciplina}`, `{codigo_disciplina}`, `{carencia_semanas}`) | `Frequência {percentual}% (abaixo de {limite}%)` |
| `alarme_faltas_dias_ativo` | Liga/desliga a regra de dias consecutivos | `true` |
| `alarme_faltas_dias_minimo` | Mínimo de dias úteis seguidos de falta | `3` |
| `alarme_faltas_dias_janela` | Janela de dias úteis recentes que a sequência precisa tocar | `4` |
| `alarme_faltas_dias_critico` | Tamanho da sequência que vira `critico` | `4` |
| `alarme_faltas_dias_mensagem` | Texto do alerta (campos `{dias}`, `{datas}`, `{primeira_falta}`, `{ultima_falta}`, `{minimo}`, `{janela}`) | `{dias} dias úteis: {datas}` |
| `alarme_faltas_semanas_ativo` | Liga/desliga a regra de semanas consecutivas | `true` |
| `alarme_faltas_semanas_total` | Semanas seguidas em que faltou em todas as aulas da disciplina | `3` |
| `alarme_faltas_semanas_janela_dias` | Recência da última falta da sequência (dias) | `7` |
| `alarme_faltas_semanas_severidade` | `alto` ou `critico` | `critico` |
| `alarme_faltas_semanas_mensagem` | Texto do alerta (campos `{semanas}`, `{ultima_falta}`, `{disciplina}`, `{codigo_disciplina}`, `{janela_dias}`) | `Faltas em {semanas} semanas consecutivas na disciplina` |

---

### `usuario_cursos`

Cursos autorizados para um usuário com perfil `coordenador_curso`.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `usuario_id` | INTEGER | sim (PK, FK) | → `usuarios.id` |
| `curso_id` | INTEGER | sim (PK, FK) | → `cursos.id` |

**ON DELETE CASCADE** nas duas FKs.

---

### `coletas`

Cada execução de importação de frequência (histórico).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `executada_em` | TEXT | sim | Momento da importação |
| `data_inicial` | TEXT | não | Início do período (ISO `AAAA-MM-DD`) |
| `data_final` | TEXT | não | Fim do período |
| `data_referencia` | TEXT | não | “Hoje” simulado dos critérios |
| `total_alunos` | INTEGER | sim | Contagem na importação |
| `total_disciplinas` | INTEGER | sim | Contagem na importação |
| `total_faltas_dia` | INTEGER | sim | Contagem na importação |
| `origem` | TEXT | não | Ex.: `tabela_frequencia.json` |
| `status` | TEXT | não | `em_andamento` (pipeline rodando), `completa` ou `falhou`; nulo = coleta antiga ou importação manual fora do pipeline |

Datas de período vêm de `config/consultas.json`. O portal (`ultimaColeta()`) e a coleta
anterior de `gerar_alarmes.py` usam só coletas completas (ou sem status).

---

### `coleta_execucoes`

Rodadas do pipeline (`executar_coleta.py`), inclusive as que falharam antes de criar a
coleta. A última que falhou ou não terminou em 3 horas gera um aviso no topo do portal.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `iniciada_em` | TEXT | sim | Início da rodada |
| `terminada_em` | TEXT | não | Fim (nulo enquanto roda ou se foi interrompida) |
| `status` | TEXT | sim | `em_andamento`, `concluida` ou `falhou` |
| `passo_falhou` | TEXT | não | Script que parou a rodada |
| `coleta_id` | INTEGER | não (FK) | → `coletas.id` criada na rodada, se chegou a criar |

---

### `contatos_aluno`

Contatos com o aluno: registro permanente, fora da limpeza de coletas. Registrar um
contato **não encerra** o caso. Na primeira abertura do banco, copia os e-mails de
`alarme_emails` e os contatos que antes ficavam nos alarmes tratados.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `aluno_id`, `curso_id` | INTEGER | sim (FK) | → `alunos.id`, `cursos.id` |
| `data_contato` | TEXT | sim | Dia em que o contato aconteceu (não o do registro) |
| `canal` | TEXT | sim | `email`, `email_automatico`, `whatsapp`, `telefone`, `presencial`, `assistencia` ou `nao_informado` |
| `origem` | TEXT | sim | `manual` (tela), `automatico` (e-mail do MAPA) ou `migrado` |
| `conseguiu_falar` | INTEGER | não | `1` sim, `0` não, nulo = não se aplica |
| `motivo` | TEXT | não | Motivo principal das faltas (lista em `ContatoRepository::MOTIVOS`, provisória) |
| `observacao` | TEXT | não | Até 500 caracteres |
| `codigo_disciplina` | TEXT | não | Disciplina de onde o contato partiu |
| `registrado_em` | TEXT | sim | Momento do registro |
| `registrado_por` | INTEGER | não (FK) | → `usuarios.id` |
| `alarme_email_id` | INTEGER | não | Envio de origem (`alarme_emails.id`); único, sem FK |

**Índice:** `idx_contatos_aluno_aluno` em `(aluno_id, curso_id, data_contato)`.

Cada e-mail enviado é um contato. `alarme_emails` guarda um envio por coleta e aluno; se
sai outro e-mail na mesma coleta (o automático e depois o botão, por exemplo), o contato
anterior fica como estava e o vínculo `alarme_email_id` passa para o contato novo.

---

### `contato_alarmes`

Alarmes cobertos por cada contato (o e-mail lista os alarmes; o contato registrado na
tela cobre os alarmes do aluno, ou só os da disciplina, na coleta).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `contato_id` | INTEGER | sim (FK) | → `contatos_aluno.id` (apaga junto) |
| `alarme_id` | INTEGER | sim | Linha de `alarmes` na coleta da ação (sem FK: some quando a coleta é regenerada) |
| `aluno_id`, `curso_id`, `codigo_disciplina`, `tipo` | — | não | Chave do alarme, gravada junto: liga a ação ao alarme mesmo depois que a linha some |

**Índices:** `idx_contato_alarmes_alarme` em `(alarme_id)`; `idx_contato_alarmes_chave` em
`(aluno_id, curso_id, codigo_disciplina, tipo)` (criado na migração). Os vínculos antigos
recebem a chave uma vez, na primeira abertura do banco, enquanto a linha de alarmes existe.

---

### `alarme_episodios`

Episódios de alarme (`python/gerar_episodios.py`, no fim de cada coleta): a sequência de
coletas completas em que o mesmo alarme (aluno, curso, disciplina, tipo) aparece no
semestre. Base da lista de **Alertas resolvidos** e da tela **Resultados por curso**.
Detalhes e regras: [resultados-alarmes.md](resultados-alarmes.md).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `semestre_inicio`, `semestre_fim` | TEXT | sim | `data_inicial` e `data_final` das coletas (o semestre) |
| `aluno_id`, `curso_id`, `codigo_disciplina`, `tipo` | — | sim | Chave do alarme (`codigo_disciplina` vazio = alarme do curso) |
| `disciplina`, `id_turma` | — | não | Da última coleta com o alarme |
| `numero` | INTEGER | sim | 1º, 2º… episódio da chave no semestre |
| `inicio`, `coleta_inicio` | — | sim | Primeira coleta do episódio |
| `ultima_presenca`, `coleta_ultima` | — | sim | Última coleta em que o alarme estava |
| `severidade_max`, `primeiro_critico` | TEXT | — | Maior severidade; dia da 1ª coleta crítica (nulo = nunca crítico) |
| `status` | TEXT | sim | `ativo` (na última coleta), `observacao` (sumiu e ainda não confirmou), `encerrado` |
| `ausente_desde`, `coleta_ausente` | — | não | Primeira coleta sem o alarme |
| `desfecho` | TEXT | não | `resolvido`, `trancou`, `saiu`, `regra_mudou` ou `fim_semestre` |
| `fim` | TEXT | não | Dia em que sumiu (encerrado) |
| `recaida`, `recaiu`, `recaiu_em` | — | sim | Começou depois de um resolvido; resolvido que voltou (e quando) |
| `aulas_ausente` | INTEGER | sim | Dias de aula com chamada lançada enquanto ausente (na última avaliação) |
| `acoes_auto`, `acoes_equipe`, `primeira_acao`, `primeira_acao_equipe` | — | — | Ações no episódio (recontadas a cada rodada) |

**Regras:** sumiu por menos de 14 dias e voltou = o mesmo episódio. Ficou 14 dias ou mais
fora, com 3 ou mais dias de aula com chamada lançada no período e o aluno cursando =
`resolvido`. Sem aulas lançadas, continua em `observacao`. Voltou depois de resolvido =
novo episódio com `recaida = 1`. Progresso em `configuracoes.episodios_ultima_coleta`.

---

### `acompanhamento_execucoes` e `acompanhamento_alunos`

Acompanhamento dos alunos em risco do semestre atual (`gerar_efeito_contatos.py`), base
das telas de eficácia e de resultados. "Em risco" é o primeiro alarme crítico real (tabela
`alarmes`, os mesmos da tela Alarmes). Uma linha por aluno/curso em risco ou com contato;
só a última execução fica no banco.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `execucao_id` | INTEGER | sim (FK) | → `acompanhamento_execucoes.id` (coleta, período, início, data dos dados, total de alunos) |
| `aluno_id`, `curso_id` | INTEGER | sim (FK) | → `alunos.id`, `cursos.id` |
| `nivel` | TEXT | não | `cursos.curso_nivel` |
| `ingressante`, `auxilio`, `saiu` | INTEGER | sim | Ingresso no período (ou no ano, cursos anuais); auxílio estudantil; trancou ou sumiu da última coleta |
| `risco_tipo`, `risco_data`, `risco_semana` | TEXT/INTEGER | não | Primeiro alarme crítico pela referência (nulo = só contatado) |
| `antes_aulas`, `antes_faltas` | INTEGER | sim | Nas 2 semanas antes do risco |
| `retorno_aulas`, `retorno_faltas`, `retorno` | INTEGER/TEXT | não | Nas 2 semanas depois do risco; `retorno` = `voltou` (presença ≥ 75%), `parcial`, `nao_voltou`, `sem_aulas`; nulo enquanto as 2 semanas não couberem nos dados |
| `total_contatos`, `primeiro_contato`, `primeiro_canal`, `dias_ate_contato` | — | não | Contatos do semestre; dias do risco ao primeiro contato (negativo = contatado antes do risco) |
| `ultimo_contato`, `ultimo_canal`, `ultimo_falou`, `ultimo_motivo` | — | não | Último contato |
| `contato_retorno_*` | — | não | Nas 2 semanas depois do primeiro contato (mesmas classes) |
| `desde_contato_aulas`, `desde_contato_faltas` | INTEGER | sim | Do dia seguinte ao último contato até a data dos dados |
| `rep_falta`, `rematriculou` | INTEGER | não | Preenchidos no fechamento do semestre por `gerar_referencia_historica.py` |
| `manteve_aulas`, `manteve_faltas` | INTEGER | sim | Nas semanas 3 e 4 depois do risco |
| `trajetoria` | TEXT | não | `voltou_manteve` (75% ou mais nas semanas 1-2 e 3-4), `voltou_recaiu`, `nao_voltou`, `sem_aulas`; nulo enquanto as 4 semanas não couberem nos dados |

**`acompanhamento_disciplinas`:** a mesma trajetória só na disciplina, para cada aluno com
alarme crítico nela (`risco_data` = 1º crítico dos episódios da disciplina; mínimo de 2 dias
de aula por janela). **`acompanhamento_totais`:** alunos no semestre por curso
(`codigo_disciplina` vazio) e por disciplina do curso, com o nome da disciplina — o
denominador de "alarme crítico por 100 alunos".

---

### `referencia_historica_alunos`

Um semestre fechado analisado com a mesma regra de referência
(`gerar_referencia_historica.py`): uma linha por aluno/curso com disciplinas semestrais,
**sem identificar o aluno**. É o "antes do MAPA" da tela Resultados por curso
(`com_mapa = 0`). Regerar um período apaga e regrava as linhas dele.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `periodo` | TEXT | sim | AAAA/S |
| `com_mapa` | INTEGER | sim | 1 se houve contatos do MAPA no período |
| `curso_id`, `nome_curso`, `nivel` | — | não | Curso (id quando o nome existe em `cursos`) |
| `ingressante` | INTEGER | sim | Ingresso no período |
| `risco_tipo`, `risco_semana` | TEXT/INTEGER | não | Primeiro alarme crítico pela referência |
| `retorno` | TEXT | não | Nas 2 semanas depois do risco (mesmas classes do acompanhamento) |
| `trajetoria` | TEXT | não | Semanas 1-2 e 3-4 depois do risco (mesmas classes do acompanhamento) |
| `presenca_inicio` | REAL | não | % de presença nas 4 primeiras semanas |
| `rep_falta`, `reprovou` | INTEGER | sim | Reprovou por falta / reprovou em alguma disciplina |
| `rematriculou` | INTEGER | não | Matriculado no semestre seguinte (nulo sem as matrículas dele) |
| `concluiu` | INTEGER | sim | Status concluído, formado, defendido ou formando |

---

### `alarme_config_historico`

Uma linha por gravação das regras em Configurações → Alarmes, com a configuração inteira
em JSON. A primeira gravação guarda antes a que estava em vigor.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `config_json` | TEXT | sim | Configuração completa |
| `salvo_em` | TEXT | sim | Momento da gravação |
| `salvo_por` | INTEGER | não (FK) | → `usuarios.id` |
| `observacao` | TEXT | não | Ex.: configuração anterior ao histórico |

---

### `alunos`

Dimensão aluno (login + matrícula).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `login` | TEXT | sim | Login SIGAA |
| `matricula` | TEXT | sim | Matrícula |
| `nome` | TEXT | sim | Nome civil / cadastral |
| `nome_social` | TEXT | não | Nome social (quando houver) |
| `email` | TEXT | não | E-mail (a API pode retornar nulo) |

**Unique:** `(login, matricula)`.

---

### `cursos`

Dimensão curso.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `nome_curso` | TEXT | sim (UNIQUE) | Nome do curso |

---

### `professores`

Docentes da consulta de matriculados (`resposta_matriculas.json`).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `cpf` | TEXT | sim (UNIQUE) | CPF com 11 dígitos |
| `nome` | TEXT | sim | Nome do professor |
| `email` | TEXT | não | E-mail (`email_docente` na API de matriculados) |

---

### `disciplina_professores`

Vínculo N:N entre código da disciplina e professor.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `codigo_disciplina` | TEXT | sim | Código (ex.: `POA-GOP001`) |
| `disciplina` | TEXT | sim | Nome da disciplina |
| `professor_id` | INTEGER | sim (FK) | → `professores.id` |
| `tipo_docente` | TEXT | não | Ex.: `Docente`, `Docente externo` |

**Unique:** `(codigo_disciplina, professor_id)`.  
**Índice:** `idx_disciplina_professores_codigo` em `codigo_disciplina`.  
**ON DELETE CASCADE** na FK para `professores`.

---

## Turmas

Uma disciplina pode ter várias turmas no SIGAA, com horário, professores e
chamada próprios (ex.: Turma 01 e Turma 02 de `POA-SSI115`). A turma do aluno
vem de `resposta_matriculas.json` (`id_turma`, casada por `id_discente` +
código da disciplina) e é gravada em `frequencia_disciplina.id_turma` e
`alarmes.id_turma`.

Quando a turma não é identificada (`id_turma` nulo), tudo volta aos dados por
disciplina/curso: `disciplina_aulas`, `disciplina_chamadas`,
`disciplina_ultima_aula` e `disciplina_professores`.

Uma turma pode ter alunos de mais de um curso. As tabelas por curso
(`turma_ultima_aula`) têm uma linha por curso, mas a data é a da turma inteira.

### `turmas`

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id_turma` | INTEGER | sim (PK) | Id da turma no SIGAA |
| `codigo_disciplina` | TEXT | sim | Código da disciplina |
| `disciplina` | TEXT | sim | Nome da disciplina |
| `nome_turma` | TEXT | sim | Ex.: `Turma 01` (padrão `''`) |
| `turno_turma` | TEXT | não | Horário bruto do SIGAA |
| `dias_semana` | TEXT | sim | Dias de aula derivados de `turno_turma` |
| `atualizado_em` | TEXT | sim | Última atualização |

Gravada por `importar_grade.py`; `importar_professores.py` e
`importar_chamadas.py` só criam a linha mínima se a turma ainda não existir.  
**Índice:** `idx_turmas_codigo` em `codigo_disciplina`.

### `turma_aulas`

Datas efetivas de aula de cada turma (de `turno_turma`, segunda a sábado, sem
feriados). Ao cadastrar um feriado no portal, a data sai daqui e de
`disciplina_aulas`.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `id_turma` | INTEGER | sim (FK) | → `turmas.id_turma` |
| `data_aula` | TEXT | sim | Data ISO |

**Unique:** `(id_turma, data_aula)`. **Índice:** `idx_turma_aulas_data`.

### `turma_professores`

Professores de cada turma (substituídos a cada `importar_professores.py`).
Define o escopo do perfil professor e quem recebe os e-mails de chamada e o
resumo de alarmes da turma.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `id_turma` | INTEGER | sim (FK) | → `turmas.id_turma` |
| `professor_id` | INTEGER | sim (FK) | → `professores.id` |
| `tipo_docente` | TEXT | não | Ex.: `Docente` |

**Unique:** `(id_turma, professor_id)`. **Índice:** `idx_turma_professores_professor`.

### `turma_chamadas`

Histórico de datas de chamada da turma: a maior `ultima_aula_ministrada`
entre os alunos da turma em cada coleta.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `id_turma` | INTEGER | sim (FK) | → `turmas.id_turma` |
| `data_chamada` | TEXT | sim | Data ISO |
| `coleta_id` | INTEGER | sim (FK) | Coleta em que a data foi vista pela última vez |

**Unique:** `(id_turma, data_chamada)`.  
Turma nova que é a única da disciplina no curso herda as datas de
`disciplina_chamadas` (histórico de antes da separação por turma).

### `turma_ultima_aula`

Snapshot da última chamada de cada turma por curso na coleta (base da tela
Chamadas e do efeito dos contatos).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `coleta_id` | INTEGER | sim (FK) | → `coletas.id` |
| `id_turma` | INTEGER | sim (FK) | → `turmas.id_turma` |
| `curso_id` | INTEGER | sim (FK) | → `cursos.id` |
| `data_ultima_aula` | TEXT | não | Data ISO; nulo = turma ainda sem chamada |

**Unique:** `(coleta_id, id_turma, curso_id)`.

### `turma_chamada_emails`

E-mails automáticos de chamada em atraso enviados aos professores da turma
(um por turma e data esperada, mesmo com alunos de vários cursos). Envios
antigos por disciplina continuam em `chamada_emails` e são respeitados para
não repetir o aviso.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `id_turma` | INTEGER | sim (FK) | → `turmas.id_turma` |
| `data_esperada` | TEXT | sim | Data da chamada que faltou |
| `destinatarios` | TEXT | sim | E-mails avisados |
| `enviado_em` | TEXT | sim | Data/hora do envio |
| `coleta_id` | INTEGER | não (FK) | → `coletas.id` (SET NULL) |

**Unique:** `(id_turma, data_esperada)`.

---

### `frequencia_disciplina`

Snapshot de frequência por disciplina em uma coleta.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `coleta_id` | INTEGER | sim (FK) | → `coletas.id` |
| `aluno_id` | INTEGER | sim (FK) | → `alunos.id` |
| `curso_id` | INTEGER | sim (FK) | → `cursos.id` |
| `codigo_disciplina` | TEXT | sim | Código (ex.: `POA-PAN203`) |
| `disciplina` | TEXT | sim | Nome da disciplina |
| `horarios` | INTEGER | sim | Carga em horários |
| `ausencias` | INTEGER | sim | Ausências |
| `presencas` | INTEGER | sim | Presenças |
| `percentual_frequencia` | REAL | não | Percentual de frequência |
| `id_turma` | INTEGER | não | Turma do aluno na disciplina → `turmas.id_turma`; nulo = não identificada |

**Unique:** `(coleta_id, aluno_id, curso_id, codigo_disciplina)`.  
**Índices:** `idx_freq_percentual` em `percentual_frequencia`; `idx_frequencia_disciplina_turma` em `(coleta_id, id_turma)`.  
**ON DELETE CASCADE** nas FKs para `coletas`, `alunos` e `cursos`.

Nos integrados com frequência anual (`frequencia_curso.frequencia_desde`
preenchido), `horarios`, `ausencias`, `presencas` e `percentual_frequencia`
somam o ano letivo (ver [Frequência anual dos integrados](#frequência-anual-dos-integrados)).

---

### `frequencia_curso`

Totais de frequência do aluno no curso em uma coleta.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `coleta_id` | INTEGER | sim (FK) | → `coletas.id` |
| `aluno_id` | INTEGER | sim (FK) | → `alunos.id` |
| `curso_id` | INTEGER | sim (FK) | → `cursos.id` |
| `horarios` | INTEGER | sim | Horários no curso |
| `ausencias` | INTEGER | sim | Ausências |
| `presencas` | INTEGER | sim | Presenças |
| `percentual_frequencia` | REAL | não | Percentual do curso (inteiro, como a API) |
| `data_inicio_aulas` | TEXT | não | Matrícula atrasada: dia a partir do qual as aulas contam (ISO); nulo = desde o início |
| `frequencia_desde` | TEXT | não | Integrados: início do ano letivo (ISO) quando os números somam o ano; nulo = só o intervalo da coleta |

**Unique:** `(coleta_id, aluno_id, curso_id)`.  
**ON DELETE CASCADE** nas FKs.

#### Frequência anual dos integrados

Os cursos integrados (`cursos.curso_nivel = N`, ingresso `AAAA/0`) são anuais,
mas a coleta consulta só o intervalo do semestre (`frequencia_data_inicial` a
`frequencia_data_final`). Os meses encerrados do ano letivo (de
`integrados_data_inicio` até a véspera de `frequencia_data_inicial`) ficam em
`data/json/integrados_anual_AAAA.json`, gerado sob demanda pela tela
Configuração da API → "Buscar meses encerrados"
(`python/consulta_integrados_anual.py`).

A cada coleta, `analisar_frequencia.py` soma esses meses ao intervalo atual e
`importar_frequencia.py` grava o resultado em `frequencia_curso` e
`frequencia_disciplina`, com `frequencia_desde` = início do ano. Se o arquivo
faltar ou não cobrir o período inteiro, a coleta avisa e o integrado fica só
com o semestre (`frequencia_desde` nulo).

A tela Frequência corrente lê a última coleta (`frequencia_curso` e
`frequencia_disciplina`), então mostra o ano letivo dos integrados, marcados com `**`.

Continuam só com o semestre: `faltas_dia` (regras de faltas consecutivas) e o
passe livre (`passe_livre_*`).

---

### `faltas_dia`

Uma linha por data de falta (base de séries temporais e regras de janela).

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `coleta_id` | INTEGER | sim (FK) | → `coletas.id` |
| `aluno_id` | INTEGER | sim (FK) | → `alunos.id` |
| `curso_id` | INTEGER | sim (FK) | → `cursos.id` |
| `codigo_disciplina` | TEXT | sim | Código da disciplina |
| `data_falta` | TEXT | sim | Data ISO `AAAA-MM-DD` |

**Unique:** `(coleta_id, aluno_id, curso_id, codigo_disciplina, data_falta)`.  
**Índice:** `idx_faltas_data` em `data_falta`.  
**ON DELETE CASCADE** nas FKs.

---

### `alarmes`

Sinais de risco de evasão gerados a partir da coleta.

| Coluna | Tipo | Obrigatório | Descrição |
|--------|------|-------------|-----------|
| `id` | INTEGER | sim (PK) | Identificador |
| `coleta_id` | INTEGER | sim (FK) | → `coletas.id` |
| `aluno_id` | INTEGER | sim (FK) | → `alunos.id` |
| `curso_id` | INTEGER | sim (FK) | → `cursos.id` |
| `codigo_disciplina` | TEXT | sim | Código; vazio (`''`) se o alarme for agregado ao curso |
| `disciplina` | TEXT | não | Nome da disciplina |
| `tipo` | TEXT | sim | Ver [tipos de alarme](#tipos-de-alarme) |
| `severidade` | TEXT | sim | `alto` ou `critico` (padrão `alto`) |
| `mensagem` | TEXT | sim | Texto curto para a UI |
| `detalhe_json` | TEXT | não | Payload JSON (percentuais, datas, semanas) |
| `gerado_em` | TEXT | sim | Momento da geração |
| `visualizado` | INTEGER | sim | `0` caso aberto, `1` encerrado (padrão `0`) |
| `visualizado_em` | TEXT | não | Data/hora do encerramento |
| `visualizado_por` | INTEGER | não (FK) | → `usuarios.id` (quem encerrou) |
| `contato_tipo` | TEXT | não | Só em alarmes encerrados antes da separação entre contato e encerramento: o contato que os encerrou |
| `id_turma` | INTEGER | não | Turma do aluno na disciplina → `turmas.id_turma`; nulo = alarme do curso ou turma não identificada |
| `email_enviado_em` | TEXT | não | O e-mail ao aluno já incluiu este alarme; passa de coleta em coleta enquanto o alarme continuar, e o aluno não recebe outro e-mail no mesmo episódio |
| `fechamento` | TEXT | não | Como foi encerrado: `manual` (tela) ou `retorno` (voltou a frequentar); nulo = encerrado ao registrar contato, como era antes |

Os contatos ficam em [`contatos_aluno`](#contatos_aluno); registrar contato não encerra o alarme.

**Unique:** `(coleta_id, aluno_id, curso_id, codigo_disciplina, tipo)`.  
**Índice:** `idx_alarmes_visualizado` em `visualizado`.  
**ON DELETE CASCADE** em coleta/aluno/curso; **ON DELETE SET NULL** em `visualizado_por`.

---

## Relacionamentos

| De | Para | Cardinalidade | Regra |
|----|------|---------------|--------|
| `frequencia_disciplina.coleta_id` | `coletas.id` | N:1 | CASCADE |
| `frequencia_disciplina.aluno_id` | `alunos.id` | N:1 | CASCADE |
| `frequencia_disciplina.curso_id` | `cursos.id` | N:1 | CASCADE |
| `frequencia_curso.coleta_id` | `coletas.id` | N:1 | CASCADE |
| `frequencia_curso.aluno_id` | `alunos.id` | N:1 | CASCADE |
| `frequencia_curso.curso_id` | `cursos.id` | N:1 | CASCADE |
| `faltas_dia.coleta_id` | `coletas.id` | N:1 | CASCADE |
| `faltas_dia.aluno_id` | `alunos.id` | N:1 | CASCADE |
| `faltas_dia.curso_id` | `cursos.id` | N:1 | CASCADE |
| `alarmes.coleta_id` | `coletas.id` | N:1 | CASCADE |
| `alarmes.aluno_id` | `alunos.id` | N:1 | CASCADE |
| `alarmes.curso_id` | `cursos.id` | N:1 | CASCADE |
| `alarmes.visualizado_por` | `usuarios.id` | N:1 | SET NULL |
| `disciplina_professores.professor_id` | `professores.id` | N:1 | CASCADE |
| `turma_professores.id_turma` | `turmas.id_turma` | N:1 | CASCADE |
| `turma_professores.professor_id` | `professores.id` | N:1 | CASCADE |
| `turma_aulas.id_turma` | `turmas.id_turma` | N:1 | CASCADE |
| `turma_chamadas.id_turma` | `turmas.id_turma` | N:1 | CASCADE |
| `turma_ultima_aula.id_turma` | `turmas.id_turma` | N:1 | CASCADE |
| `turma_chamada_emails.id_turma` | `turmas.id_turma` | N:1 | CASCADE |
| `usuario_cursos.usuario_id` | `usuarios.id` | N:1 | CASCADE |
| `usuario_cursos.curso_id` | `cursos.id` | N:1 | CASCADE |

Não há FK direta de `faltas_dia` / `alarmes` para `frequencia_disciplina`: o vínculo com a disciplina é pelo campo `codigo_disciplina` (mais `aluno_id`, `curso_id` e `coleta_id`).

`frequencia_disciplina.id_turma` e `alarmes.id_turma` não têm FK declarada
(colunas acrescentadas por migração em bancos já existentes); apontam para
`turmas.id_turma`.

---

## Tipos de alarme

Os tipos são fixos; **os critérios e as mensagens são configuráveis** em
Configurações → Alarmes (chaves `alarme_*` de `configuracoes`). Entre parênteses,
o valor padrão de cada parâmetro:

| Tipo | Critério | Escopo típico |
|------|----------|---------------|
| `percentual_baixo` | Frequência abaixo do limite (75%) na disciplina, após a carência (3 semanas) da primeira aula da turma do aluno (`turma_aulas`; sem turma, `disciplina_aulas`); abaixo do limite crítico (50%) a severidade é `critico`. Integrados com frequência anual: percentual do ano letivo, carência contada de `frequencia_desde` e mensagem terminada em ", no ano letivo desde DD/MM/AAAA" | Por disciplina (com a turma) |
| `faltas_4dias` | Mínimo de dias úteis seguidos de falta (3) tocando a janela de dias úteis recentes (4); a partir de certo tamanho (4) vira `critico` | Por aluno/curso (agregado) |
| `faltas_3semanas` | N semanas ISO consecutivas em que o aluno faltou em **todas** as aulas previstas da sua turma (`turma_aulas`; sem turma, `disciplina_aulas`); semana incompleta não conta; última falta dentro da janela de recência (7 dias); severidade configurável (`critico`) | Por disciplina (com a turma) |

Cada regra pode ser desligada no portal — os alarmes **abertos** daquele tipo
somem na geração seguinte (os já tratados continuam preservados).

Gerados por `python/gerar_alarmes.py` com a `data_referencia` de `config/consultas.json`
e os parâmetros de `configuracoes` (ver `python/config_alarmes.py`).

---

## Como popular / regenerar

Use o pipeline completo:

```bash
python3 python/executar_coleta.py
```

Ordem das etapas e o que cada uma lê/gera: [`python/README.md`](../python/README.md).

O schema é aplicado automaticamente na primeira conexão PHP (`Database.php`) ou Python (`db.py`).

---

## Consultas usuais no analytics

- Frequência média por curso → `frequencia_disciplina` + `cursos`
- Faltas por dia da semana → `strftime('%w', data_falta)` em `faltas_dia`
- Evolução mensal de faltas → `strftime('%Y-%m', data_falta)` em `faltas_dia`
- Disciplinas críticas → `AVG(percentual_frequencia)` com filtro &lt; 75%, uma linha por turma e curso (`GROUP BY id_turma`)
- Chamadas em atraso → `turma_ultima_aula` + `turma_aulas`; disciplina/curso sem turma em `disciplina_ultima_aula` + `disciplina_aulas`
- Alarmes abertos → `alarmes` onde `visualizado = 0`
