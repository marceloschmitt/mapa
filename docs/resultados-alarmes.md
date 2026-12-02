# Alarmes resolvidos e resultados por curso — contexto

Documento de contexto para quem for mexer em **Alertas resolvidos** (tela Alarmes) e na
tela **Resultados por curso** (`/index.php/resultados`, só administrador). Reúne o que foi
decidido, as regras, de onde vêm os números, onde fica cada coisa no código e os limites.
A análise que motivou as mudanças está no documento "Alarmes resolvidos e retenção"
(proposta levada ao Marcelo em 24/11/2026).

---

## 1. Por que mudou

A proposta inicial era contar **quantas ações foram necessárias para resolver cada alarme**
e mostrar **quais disciplinas e cursos resolvem mais**. A análise mostrou três problemas:

- **"Resolvido" (o alarme sumiu da coleta) não é retenção.** As regras de dias seguidos e
  de 3 semanas olham uma janela recente: basta o aluno ir a uma aula para o alarme sumir.
  No banco local, sem nenhum contato, 52% a 76% dos alarmes de dias seguidos e cerca de 40%
  dos de 3 semanas sumiram de uma coleta para a outra; 10% a 21% dos que somem voltam depois.
- **"Ações até resolver" mede a duração do alarme.** O e-mail automático é reenviado a cada
  14 dias: quem demora mais a voltar recebe mais e-mails, por construção.
- **Ranking por disciplina mostra ruído.** Com 8 alarmes e taxa real de 60%, o intervalo de
  95% vai de 29% a 85%.

A solução mede **por aluno**, em três camadas (o que a equipe fez, se o aluno voltou e se
manteve, como terminou o semestre), agrupado por curso. A contagem de ações ficou como
informação de apoio, e a lista de resolvidas passou a usar **episódios** com confirmação.

## 2. Decisões

| Decisão | Escolha |
|---|---|
| Quando um alarme está resolvido | Ficou **14 dias ou mais** fora, com **3 ou mais dias de aula com chamada lançada** nesse período e o aluno cursando. Antes disso: em observação. |
| Volta rápida | Sumiu por menos de 14 dias e voltou = o mesmo episódio (as ações se somam) |
| Volta depois de resolvido | Novo episódio com `recaida = 1`; o anterior fica `recaiu = 1` e continua na lista de resolvidas, com a data em que voltou |
| E-mail automático conta como ação? | Sim, mas sempre separado das ações da equipe |
| Quem vê Resultados por curso | Só administrador (item de menu oculto para os outros perfis) |
| Detalhe | Curso no painel; disciplina ao clicar no curso; percentual só com 20 alunos ou mais; nunca por professor |
| Período | Semestre atual, com 2025/2 e 2026/1 como referência "antes do MAPA" |
| Unidade dos números do painel | O aluno no curso (cada aluno conta uma vez, mesmo com vários alarmes) |

## 3. Episódios de alarme (`python/gerar_episodios.py` → `alarme_episodios`)

Um episódio é a sequência de coletas completas em que o mesmo alarme (aluno, curso,
disciplina, tipo) aparece, dentro do semestre (`coletas.data_inicial`/`data_final`).

| Situação | Resultado |
|---|---|
| Alarme na coleta | Episódio `ativo` (novo, se não havia um aberto) |
| Sumiu | `observacao`, com `ausente_desde` = dia da 1ª coleta sem ele |
| Voltou antes de 14 dias | Volta a `ativo`: o mesmo episódio |
| 14 dias ou mais fora, com 3 dias de aula lançados e o aluno cursando | `encerrado`, `resolvido`, `fim = ausente_desde` |
| 14 dias ou mais fora, sem aulas lançadas | Continua em `observacao` (recesso, fim das aulas, chamada atrasada) |
| Trancou o curso ou a disciplina | `trancou` |
| Aluno ou disciplina fora da coleta | `saiu` |
| A regra do tipo foi desligada ou alterada entre a última coleta com o alarme e a primeira sem | `regra_mudou` (compara `alarme_config_historico`, só os parâmetros que decidem se o alarme existe) |
| O semestre mudou com o episódio aberto | `fim_semestre` |

- Roda no fim de cada coleta (`executar_coleta.py`, depois dos e-mails; se falhar, a coleta
  continua valendo) e no início de `gerar_efeito_contatos.py`. Processa as coletas completas
  ainda não vistas, em ordem (`configuracoes.episodios_ultima_coleta`); a primeira rodada
  percorre o semestre atual inteiro. `--refazer` recalcula o semestre atual.
- Se o alarme volta depois de 14 dias ou mais sem nenhuma coleta no meio que confirmasse
  (coletas esparsas, pipeline parado), o intervalo decide na volta, até a véspera.
- Aulas lançadas = dias de `turma_aulas` da turma do aluno até a última chamada
  (`turma_ultima_aula` da coleta); sem turma, a grade e a última chamada da disciplina.
  Alarme do curso (dias seguidos): aulas de qualquer disciplina ativa do aluno.
- **Ações do episódio** (`acoes_auto`, `acoes_equipe`): contatos do aluno entre o início
  do episódio e o dia em que o alarme sumiu, ligados ao alarme pela chave em
  `contato_alarmes`; contato sem nenhum vínculo com chave conta para os episódios da mesma
  disciplina (ou para todos, se não tiver disciplina). Recontadas a cada rodada, porque um
  contato pode ser registrado até 60 dias depois.

## 4. Ligação entre ação e alarme

- `contato_alarmes` passou a gravar a chave do alarme (aluno, curso, disciplina, tipo) junto
  do `alarme_id`. A linha de `alarmes` é apagada e recriada quando a coleta é regenerada; sem
  a chave, a ação perdia a ligação. Os vínculos antigos recebem a chave uma vez, na migração,
  enquanto a linha ainda existe.
- **Cada e-mail enviado é um contato.** `alarme_emails` guarda um envio por coleta e aluno;
  se sai outro e-mail na mesma coleta (automático e depois o botão, por exemplo), o contato
  anterior fica como estava e o vínculo `alarme_email_id` passa para o novo
  (`AlarmeEmailService::registrarEnvio`). A cópia do histórico e o `--sync-contatos`
  continuam sem duplicar.

## 5. Telas

### Alertas resolvidos (tela Alarmes)

`AnalyticsRepository::alarmesResolvidos` lê os episódios do semestre: resolvidos (inclusive
os que voltaram depois) e em observação. Regras mantidas do Marcelo: ao menos uma ação a
partir de 1 mês depois da 1ª aula, disciplina ainda cursada na última coleta, sem
trancamento, parcial quando a disciplina tem alarme ativo de outro tipo. Cada alarme mostra:

- selo **Resolvido**, **Parcialmente resolvido** ou **Em observação**, e **Voltou em dd/mm**
  quando recaiu;
- "Resolvido em" (ou "Sumiu em") e "alarme desde";
- "N ações: X automáticas, Y da equipe" e a trilha com o canal certo (antes, WhatsApp e
  ligação apareciam como "E-mail automático") e "(reenvio)" a partir do 2º e-mail automático.

### Resultados por curso (`/resultados`, só administrador)

Lê a mesma análise da tela de eficácia (`gerar_efeito_contatos.py`; botão "Gerar análise").
Colunas, por curso e por disciplina do curso escolhido:

| Coluna | Definição |
|---|---|
| Alarme crítico por 100 alunos | Alunos com alarme crítico ÷ alunos no semestre (`acompanhamento_totais`) |
| Contato da equipe | Alunos com alarme crítico que receberam contato que não seja o e-mail automático (lido ao vivo de `contatos_aluno`) |
| Dias até o 1º contato | Mediana, do alarme crítico ao 1º contato da equipe no dia dele ou depois |
| Voltou e manteve | 75% de presença ou mais nas 2 semanas depois do alarme crítico e nas 2 seguintes; só quem já tem as 4 semanas nos dados |
| Recaída | Entre os que voltaram, os que ficaram abaixo de 75% nas semanas 3 e 4 |
| Reprovou por falta | Preenchido no fechamento do semestre (`gerar_referencia_historica.py`) |

- Por disciplina: a trajetória só na disciplina do alarme (mínimo de 2 dias de aula por
  janela, porque a maioria tem um dia de aula por semana); o contato é com o aluno.
- **Antes do MAPA:** `referencia_historica_alunos` (com_mapa = 0), risco simulado pela regra
  de referência. Precisa rodar `gerar_referencia_historica.py` de novo para ter a trajetória.
- **Apoio:** episódios do semestre por tipo (ativos, em observação, resolvidos, recaíram,
  outros, mediana de dias até resolver) e ações até resolver (0, 1, 2, 3, 4 ou mais; só
  automáticas × com ação da equipe).

## 6. Mapa do código

| Parte | Arquivo |
|---|---|
| Episódios | `python/gerar_episodios.py` (regras puras em `Estado` e `decidir_fechamento`) |
| Pipeline | `python/executar_coleta.py` (`PASSO_EPISODIOS`) |
| Trajetória | `python/risco_referencia.py` (`trajetoria_apos`), `python/gerar_efeito_contatos.py` (`montar_indicadores`, `montar_disciplinas`, `montar_totais`) |
| Antes do MAPA | `python/gerar_referencia_historica.py` |
| Vínculo com a chave | `src/Models/ContatoRepository.php`, `src/Core/Database.php` e `python/db.py` (migração) |
| Um e-mail = um contato | `src/Services/AlarmeEmailService.php` (`registrarEnvio`) |
| Alertas resolvidos | `src/Models/AnalyticsRepository.php` (`alarmesResolvidos`), `src/Controllers/AlarmeController.php` (`agruparEnviosResolvidos`), `src/Views/alarmes/index.php` |
| Resultados por curso | `src/Models/ResultadosRepository.php`, `src/Controllers/ResultadosController.php`, `src/Views/resultados/index.php`, rotas em `src/routes.php`, menu em `src/Views/layouts/main.php` |
| Esquema | `config/schema.sql`; colunas novas em bancos antigos pelas migrações |

## 7. Testes

```bash
python3 -m unittest python/tests/test_episodios.py python/tests/test_resultados.py
php tests/php/resolvidas_test.php
php tests/php/resultados_test.php
php tests/php/contatos_test.php      # inclui um e-mail = um contato e a chave no vínculo
```

## 8. Depois do deploy

1. Fazer backup do banco.
2. Abrir o portal uma vez (ou rodar qualquer script Python): as migrações criam as colunas
   e tabelas e copiam a chave para os vínculos antigos.
3. Rodar `python3 python/gerar_episodios.py` (ou esperar a próxima coleta). A primeira
   rodada percorre o semestre inteiro; com coletas de hora em hora, pode levar alguns minutos.
4. Em Resultados por curso (ou Eficácia), clicar em **Gerar análise**.
5. Para a linha "Antes do MAPA" com a trajetória: `python3 python/gerar_referencia_historica.py 2025/2`
   e `2026/1` (com `--sem-api` se o cache `resposta_intervalo_AAAA_S.json` existir).

## 9. Limites e cuidados

- **Nada aqui prova causa.** O painel descreve; diferenças entre cursos misturam perfil de
  aluno, acaso e ação.
- **Coletas esparsas** (como no banco local, mensais) deixam as datas grosseiras; em
  produção, com coletas de hora em hora, a data de resolução é a do dia.
- **Regra alterada** só é detectada pela hora de `coletas.executada_em`: se alguém mudar a
  regra e regenerar a mesma coleta, a mudança pode passar como resolução.
- **Fim do semestre:** sem aulas lançadas, os alarmes que somem ficam em observação até o
  semestre mudar, e então fecham como `fim_semestre` (não contam como resolvidos).
- **Pendência:** medir o efeito do e-mail automático no corte de 50% (regressão descontínua),
  com os dados de produção no fim do semestre.
