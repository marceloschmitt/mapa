<?php
declare(strict_types=1);

namespace Mapa\Services;

use Mapa\Core\Database;
use Mapa\Core\Env;
use Mapa\Lib\SmtpMailer;
use Mapa\Models\AnalyticsRepository;
use Mapa\Models\ConfigRepository;
use Mapa\Models\ContatoRepository;
use Mapa\Models\CursoCoordenacaoRepository;
use PDO;
use Throwable;

class AlarmeEmailService
{
    public const CONTATO_AUTOMATICO = 'email_automatico';

    /** Staff: no máximo 1 aviso por destinatário nesta janela. */
    public const INTERVALO_DIAS = 7;

    /** Aluno: reenvia o mesmo alarme após N dias do e-mail daquele alarme. */
    public const DIAS_REENVIO_ALUNO = 14;

    private PDO $pdo;
    private ConfigRepository $config;
    private AnalyticsRepository $analytics;
    private CursoCoordenacaoRepository $cursoCoordenacao;

    public function __construct(
        ?PDO $pdo = null,
        ?ConfigRepository $config = null,
        ?AnalyticsRepository $analytics = null,
        ?CursoCoordenacaoRepository $cursoCoordenacao = null
    ) {
        $this->pdo = $pdo ?? Database::connection();
        $this->config = $config ?? new ConfigRepository($this->pdo);
        $this->analytics = $analytics ?? new AnalyticsRepository();
        $this->cursoCoordenacao = $cursoCoordenacao ?? new CursoCoordenacaoRepository($this->pdo);
    }

    /**
     * E-mails de acolhimento aos alunos com alarme critico aberto.
     *
     * @return array{enviados: int, ignorados: int, falhas: int, mensagens: list<string>}
     */
    public function processarAlunos(?int $coletaId = null): array
    {
        $resumo = $this->resumoParcial();

        $mailer = $this->prepararMailer('alunos', $resumo);
        if ($mailer === null) {
            return $resumo;
        }

        $coleta = $coletaId !== null
            ? ['id' => $coletaId]
            : $this->analytics->ultimaColeta();
        if ($coleta === null) {
            $resumo['mensagens'][] = 'Nenhuma coleta importada.';
            return $resumo;
        }
        $coletaId = (int)$coleta['id'];

        $grupos = $this->agruparAlarmesParaEnvio($coletaId);
        if ($grupos === []) {
            $resumo['mensagens'][] = 'Nenhum alarme critico pendente de e-mail ao aluno.';
            return $resumo;
        }

        // Reenvio por alarme: após DIAS_REENVIO_ALUNO do e-mail daquele alarme
        // (não exige sumir; não usa último aviso global ao aluno).
        foreach ($grupos as $grupo) {
            $destinatario = trim((string)($grupo['email'] ?? ''));

            if ($destinatario === '' || !filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
                $resumo['ignorados']++;
                $resumo['mensagens'][] = 'Sem e-mail valido: '
                    . trim((string)($grupo['nome'] ?? ''))
                    . ' (' . trim((string)($grupo['matricula'] ?? '')) . ')';
                continue;
            }

            $assunto = $this->montarAssunto();
            $corpo = $this->montarMensagem($grupo);

            try {
                $nomeAluno = trim((string)($grupo['nome'] ?? ''));
                $mailer->send(
                    [$destinatario],
                    $assunto,
                    $corpo,
                    $nomeAluno !== '' ? [$destinatario => $nomeAluno] : []
                );
                $this->registrarEnvio($coletaId, $grupo, $destinatario);
                $this->marcarAlarmesEnviados($grupo['alarme_ids']);
                $resumo['enviados']++;
            } catch (Throwable $e) {
                $resumo['falhas']++;
                $resumo['mensagens'][] = 'Falha aluno '
                    . trim((string)($grupo['matricula'] ?? ''))
                    . ': '
                    . $e->getMessage();
            }
        }

        return $resumo;
    }

    /**
     * Resumos a professores/coordenadores sobre e-mails ja enviados aos alunos.
     *
     * @return array{enviados: int, ignorados: int, falhas: int, mensagens: list<string>}
     */
    public function processarStaff(): array
    {
        $resumo = $this->resumoParcial();

        $mailer = $this->prepararMailer('staff', $resumo);
        if ($mailer === null) {
            return $resumo;
        }

        if (!$this->diaPermitidoParaEnvio('staff')) {
            $resumo['mensagens'][] = 'Envio ao staff permitido apenas as '
                . $this->rotuloDiaEnvio('staff')
                . ' (fuso America/Sao_Paulo).';
            return $resumo;
        }

        $cancelados = $this->cancelarAvisosStaffAlunosAusentes();
        if ($cancelados > 0) {
            $resumo['mensagens'][] = "Avisos staff cancelados (aluno ausente da coleta): {$cancelados}.";
        }

        $grupos = $this->gruposDeEnviosAlunoPendentesStaff();
        if ($grupos === []) {
            $resumo['mensagens'][] = 'Nenhum e-mail de aluno pendente de aviso ao staff.';
            return $resumo;
        }

        $this->enviarResumosStaff($mailer, $grupos, $resumo);

        return $resumo;
    }

    /**
     * Fecha avisos pendentes ao staff para alunos que nao estao na ultima coleta.
     *
     * @return int Quantidade de registros fechados
     */
    private function cancelarAvisosStaffAlunosAusentes(): int
    {
        $coleta = $this->analytics->ultimaColeta();
        if ($coleta === null) {
            return 0;
        }

        $statement = $this->pdo->prepare(
            'UPDATE alarme_emails
             SET staff_avisado_em = datetime(\'now\', \'localtime\')
             WHERE staff_avisado_em IS NULL
               AND (
                   NOT EXISTS (
                       SELECT 1
                       FROM frequencia_curso fc
                       WHERE fc.coleta_id = :coleta_id
                         AND fc.aluno_id = alarme_emails.aluno_id
                         AND fc.curso_id = alarme_emails.curso_id
                   )
                   OR EXISTS (
                       SELECT 1
                       FROM alunos_trancados at
                       WHERE at.coleta_id = :coleta_id2
                         AND at.aluno_id = alarme_emails.aluno_id
                         AND at.curso_id = alarme_emails.curso_id
                   )
               )'
        );
        $statement->execute([
            'coleta_id' => (int)$coleta['id'],
            'coleta_id2' => (int)$coleta['id'],
        ]);

        return $statement->rowCount();
    }

    /**
     * @return array{enviados: int, ignorados: int, falhas: int, mensagens: list<string>}
     */
    private function resumoParcial(): array
    {
        return [
            'enviados' => 0,
            'ignorados' => 0,
            'falhas' => 0,
            'mensagens' => [],
        ];
    }

    /**
     * Envio manual (professor/coordenador): mesma mensagem do automático,
     * ignora o interruptor de alarmes aos alunos (envio forçado na tela).
     * Registra o contato e marca os alarmes como avisados (sem encerrá-los).
     *
     * @param string|null $codigoDisciplina Se informado, limita aos alarmes dessa disciplina.
     * @return array{ok: bool, mensagem: string}
     */
    public function enviarForcadoAoAluno(
        int $coletaId,
        int $alunoId,
        int $cursoId,
        ?int $usuarioId = null,
        ?string $codigoDisciplina = null
    ): array {
        $resumo = $this->resumoParcial();
        $mailer = $this->prepararMailer('alunos', $resumo, true);
        if ($mailer === null) {
            return [
                'ok' => false,
                'mensagem' => $resumo['mensagens'][0] ?? 'Não foi possível preparar o envio.',
            ];
        }

        $trancados = $this->mapaTrancadosColeta($coletaId);
        if (isset($trancados[$alunoId . '|' . $cursoId])) {
            return [
                'ok' => false,
                'mensagem' => 'Aluno trancado — e-mail não é enviado.',
            ];
        }

        $grupo = $this->montarGrupoAlunoParaEnvio(
            $coletaId,
            $alunoId,
            $cursoId,
            false,
            $codigoDisciplina
        );
        if ($grupo === null) {
            return [
                'ok' => false,
                'mensagem' => $codigoDisciplina !== null
                    ? 'Nenhum alarme aberto nesta disciplina.'
                    : 'Nenhum alarme aberto para este aluno nesta coleta.',
            ];
        }

        $destinatario = trim((string)($grupo['email'] ?? ''));
        if ($destinatario === '' || !filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'mensagem' => 'Sem e-mail válido no cadastro do aluno.',
            ];
        }

        try {
            $nomeAluno = trim((string)($grupo['nome'] ?? ''));
            $mailer->send(
                [$destinatario],
                $this->montarAssunto(),
                $this->montarMensagem($grupo),
                $nomeAluno !== '' ? [$destinatario => $nomeAluno] : []
            );
            // Botão na tela = contato da equipe (canal email); cron = email_automatico.
            $this->registrarEnvio($coletaId, $grupo, $destinatario, $usuarioId);
            $this->marcarAlarmesEnviados($grupo['alarme_ids']);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'mensagem' => 'Falha ao enviar: ' . $e->getMessage(),
            ];
        }

        $sufixo = '';
        if ($codigoDisciplina !== null) {
            $nomeDisc = trim((string)($grupo['alarmes'][0]['disciplina'] ?? ''));
            $rotuloDisc = $codigoDisciplina !== ''
                ? $codigoDisciplina . ($nomeDisc !== '' ? ' — ' . $nomeDisc : '')
                : ($nomeDisc !== '' ? $nomeDisc : 'disciplina');
            $sufixo = ' (' . $rotuloDisc . ')';
        }

        return [
            'ok' => true,
            'mensagem' => 'E-mail enviado para ' . $destinatario . $sufixo . '.',
        ];
    }

    /**
     * @return array{
     *   aluno_id: int,
     *   curso_id: int,
     *   nome: string,
     *   matricula: string,
     *   email: string,
     *   nome_curso: string,
     *   alarme_ids: list<int>,
     *   alarmes: list<array<string, mixed>>
     * }|null
     */
    public function montarGrupoAlunoParaEnvio(
        int $coletaId,
        int $alunoId,
        int $cursoId,
        bool $exigirCritico = true,
        ?string $codigoDisciplina = null
    ): ?array {
        $params = [
            'coleta_id' => $coletaId,
            'aluno_id' => $alunoId,
            'curso_id' => $cursoId,
        ];
        $filtroDisc = '';
        if ($codigoDisciplina !== null) {
            $filtroDisc = ' AND al.codigo_disciplina = :codigo_disciplina';
            $params['codigo_disciplina'] = $codigoDisciplina;
        }

        if ($exigirCritico) {
            // Crítico sem e-mail recente neste alarme (email_enviado_em).
            $emailRecente = $this->sqlEmailRecenteDoAlarme('al');
            $check = $this->pdo->prepare(
                'SELECT 1
                 FROM alarmes al
                 WHERE al.coleta_id = :coleta_id
                   AND al.aluno_id = :aluno_id
                   AND al.curso_id = :curso_id
                   AND al.severidade = \'critico\'
                   AND al.visualizado = 0
                   AND NOT (' . $emailRecente . ')'
                . $filtroDisc
                . ' LIMIT 1'
            );
            $check->execute($params);
            if ($check->fetchColumn() === false) {
                return null;
            }
        }

        $statement = $this->pdo->prepare(
            'SELECT al.id, al.tipo, al.severidade, al.mensagem, al.codigo_disciplina, al.disciplina,
                    al.aluno_id, al.curso_id,
                    a.nome AS aluno_nome, a.nome_social AS aluno_nome_social,
                    a.email AS aluno_email, a.matricula,
                    c.nome_curso
             FROM alarmes al
             INNER JOIN alunos a ON a.id = al.aluno_id
             INNER JOIN cursos c ON c.id = al.curso_id
             WHERE al.coleta_id = :coleta_id
               AND al.aluno_id = :aluno_id
               AND al.curso_id = :curso_id
               AND al.visualizado = 0'
            . $filtroDisc
            . ' ORDER BY CASE al.severidade WHEN \'critico\' THEN 0 ELSE 1 END,
                      al.disciplina, al.tipo'
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();
        if ($rows === []) {
            return null;
        }

        $primeiro = $rows[0];
        $nomeSocial = trim((string)($primeiro['aluno_nome_social'] ?? ''));
        $nome = $nomeSocial !== ''
            ? $nomeSocial
            : trim((string)($primeiro['aluno_nome'] ?? ''));

        $grupo = [
            'aluno_id' => $alunoId,
            'curso_id' => $cursoId,
            'nome' => $nome,
            'matricula' => trim((string)($primeiro['matricula'] ?? '')),
            'email' => trim((string)($primeiro['aluno_email'] ?? '')),
            'nome_curso' => trim((string)($primeiro['nome_curso'] ?? '')),
            'alarme_ids' => [],
            'alarmes' => [],
        ];

        foreach ($rows as $row) {
            $grupo['alarme_ids'][] = (int)$row['id'];
            $grupo['alarmes'][] = [
                'tipo' => (string)$row['tipo'],
                'severidade' => (string)$row['severidade'],
                'mensagem' => (string)$row['mensagem'],
                'disciplina' => (string)($row['disciplina'] ?? ''),
                'codigo_disciplina' => (string)($row['codigo_disciplina'] ?? ''),
            ];
        }

        return $grupo;
    }

    /**
     * @param array{enviados: int, ignorados: int, falhas: int, mensagens: list<string>} $resumo
     * @param bool $ignorarInterruptor Se true, não exige o interruptor de alarmes_alunos/staff.
     */
    private function prepararMailer(string $tipo, array &$resumo, bool $ignorarInterruptor = false): ?SmtpMailer
    {
        if (!$this->config->permiteEnvioEmail()) {
            $resumo['mensagens'][] = 'Envio bloqueado neste ambiente (EMAIL_SEND=false no .env).';
            return null;
        }

        $emailConfig = $this->config->getEmailConfig();
        if (!$ignorarInterruptor && $tipo === 'alunos' && !$emailConfig['alarmes_alunos_enabled']) {
            $resumo['mensagens'][] = 'Envio automatico de alarmes aos alunos desligado na configuracao.';
            return null;
        }
        if (!$ignorarInterruptor && $tipo === 'staff' && !$emailConfig['alarmes_staff_enabled']) {
            $resumo['mensagens'][] = 'Envio automatico de avisos ao staff desligado na configuracao.';
            return null;
        }

        if (!$this->config->isEmailConfigured()) {
            $resumo['mensagens'][] = 'Servidor de e-mail incompleto (host/remetente).';
            $resumo['falhas']++;
            return null;
        }

        return new SmtpMailer($emailConfig);
    }

    public function montarAssunto(): string
    {
        $app = $this->stringsApp();

        return $app['short_name'] . ' — Queremos te apoiar a continuar nos estudos';
    }

    public function montarAssuntoStaffResumo(int $totalAlunos, array $papeis = []): string
    {
        $app = $this->stringsApp();
        $destino = $this->rotuloDestinatarioStaff($papeis);
        $rotulo = $totalAlunos === 1 ? '1 aluno' : "{$totalAlunos} alunos";

        return $app['short_name'] . " — Aviso para {$destino}: {$rotulo} com risco de evasão";
    }

    /**
     * @param list<array{
     *   nome: string,
     *   matricula: string,
     *   nome_curso: string,
     *   alarmes?: list<array<string, mixed>>
     * }> $entradas
     * @param list<string> $papeis
     */
    public function montarMensagemStaffResumo(array $entradas, array $papeis = []): string
    {
        $app = $this->stringsApp();
        $nomeMapa = $app['full_name'];
        $nomeCurto = $app['short_name'];
        $destino = $this->rotuloDestinatarioStaff($papeis);

        $hoje = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $data = $hoje->format('d/m/Y');

        $linhas = $this->linhasAlunosStaff($entradas, $papeis);

        $linkServidor = $this->urlPublicaServidor();
        $instrucaoAcesso = $linkServidor !== ''
            ? "Se desejar visualizar os detalhes associados aos riscos, entre em {$linkServidor} e selecione Alarmes."
            : 'Se desejar visualizar os detalhes associados aos riscos, acesse o sistema MAPA e selecione Alarmes.';

        return "Esta é uma mensagem automática do {$nomeMapa} ({$nomeCurto}), "
            . "destinada a {$destino}.\n\n"
            . "No dia {$data}, constatou-se algum risco de abandono ou evasão "
            . "dos alunos listados abaixo. Foi-lhes enviado um e-mail automático. "
            . $instrucaoAcesso
            . "\n\n"
            . implode("\n", $linhas)
            . "\n\n"
            . "Este e-mail é apenas informativo. Por favor, não responda a esta mensagem.\n\n"
            . "Atenciosamente,\n"
            . $nomeCurto;
    }

    /**
     * @param list<string> $papeis
     */
    private function rotuloDestinatarioStaff(array $papeis): string
    {
        $temCoord = in_array('coordenador', $papeis, true);
        $temProf = in_array('professor', $papeis, true);

        if ($temCoord) {
            return 'coordenadores de curso';
        }
        if ($temProf) {
            return 'professores';
        }

        return 'coordenadores de curso ou professores';
    }

    /**
     * @param list<array{
     *   nome: string,
     *   matricula: string,
     *   nome_curso: string,
     *   alarmes?: list<array<string, mixed>>
     * }> $entradas
     * @param list<string> $papeis
     * @return list<string>
     */
    private function linhasAlunosStaff(array $entradas, array $papeis): array
    {
        $somenteProfessor = in_array('professor', $papeis, true);

        $itens = [];
        foreach ($entradas as $entrada) {
            $nomeAluno = trim((string)($entrada['nome'] ?? 'estudante'));

            if ($somenteProfessor) {
                $alarmes = $entrada['alarmes'] ?? [];
                if ($alarmes === []) {
                    $itens[] = ['nome' => $nomeAluno, 'sufixo' => ''];
                    continue;
                }
                foreach ($alarmes as $alarme) {
                    $itens[] = [
                        'nome' => $nomeAluno,
                        'sufixo' => $this->descreverAlarme($alarme, true),
                    ];
                }
                continue;
            }

            $nomeCurso = trim((string)($entrada['nome_curso'] ?? ''));
            $itens[] = ['nome' => $nomeAluno, 'sufixo' => $nomeCurso];
        }

        usort(
            $itens,
            static function (array $a, array $b): int {
                $cmp = strcasecmp($a['nome'], $b['nome']);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcasecmp($a['sufixo'], $b['sufixo']);
            }
        );

        $linhas = [];
        foreach ($itens as $item) {
            $sufixo = trim((string)($item['sufixo'] ?? ''));
            $linhas[] = $sufixo !== ''
                ? '• ' . $item['nome'] . ' — ' . $sufixo
                : '• ' . $item['nome'];
        }

        return $linhas;
    }

    private function urlPublicaServidor(): string
    {
        return $this->config->getAppUrl();
    }

    /**
     * @param array{nome: string} $grupo
     * @deprecated Usado apenas em testes legados; preferir montarAssuntoStaffResumo().
     */
    public function montarAssuntoStaff(array $grupo): string
    {
        return $this->montarAssuntoStaffResumo(1);
    }

    /**
     * @param array{
     *   nome: string,
     *   matricula: string,
     *   nome_curso: string,
     *   alarmes: list<array<string, mixed>>
     * } $grupo
     * @deprecated Usado apenas em testes legados; preferir montarMensagemStaffResumo().
     */
    public function montarMensagemStaff(array $grupo): string
    {
        return $this->montarMensagemStaffResumo([$grupo]);
    }

    /**
     * @param array{
     *   nome: string,
     *   nome_curso: string,
     *   alarmes: list<array<string, mixed>>
     * } $grupo
     */
    public function montarMensagem(array $grupo): string
    {
        $app = $this->stringsApp();
        $nomeMapa = $app['full_name'];
        $nomeCurto = $app['short_name'];
        $nomeAluno = trim((string)($grupo['nome'] ?? 'estudante'));
        $nomeCurso = trim((string)($grupo['nome_curso'] ?? 'seu curso'));

        $linhas = [];
        foreach ($grupo['alarmes'] as $alarme) {
            $linhas[] = '• ' . $this->descreverAlarme($alarme, false);
        }

        return "Esta é uma mensagem automática do {$nomeMapa} ({$nomeCurto}).\n\n"
            . "Olá, {$nomeAluno},\n\n"
            . "Estamos preocupados com você e queremos que saiba que não está "
            . "sozinho(a) nessa jornada.\n\n"
            . "Percebemos alguns sinais de que sua frequência no curso {$nomeCurso} "
            . "merece atenção:\n\n"
            . implode("\n", $linhas)
            . "\n\n"
            . "Sabemos que a vida acadêmica pode ter momentos difíceis. "
            . "Você já conversou com algum professor ou com o coordenador do curso? "
            . "Estamos aqui para ajudar — procure a coordenação ou a Assistência "
            . "Estudantil do campus. Juntos, podemos encontrar caminhos para você "
            . "seguir firme nos estudos.\n\n"
            . "Conte conosco.\n\n"
            . "Este e-mail foi gerado automaticamente. Por favor, não responda "
            . "a esta mensagem.\n\n"
            . "Atenciosamente,\n"
            . $nomeCurto;
    }

    /**
     * @param list<array{
     *   aluno_id: int,
     *   curso_id: int,
     *   nome: string,
     *   matricula: string,
     *   email: string,
     *   nome_curso: string,
     *   alarme_ids: list<int>,
     *   alarmes: list<array<string, mixed>>
     * }> $gruposEnviados
     * @param array{enviados: int, ignorados: int, falhas: int, mensagens: list<string>} $resumo
     */
    private function enviarResumosStaff(SmtpMailer $mailer, array $gruposEnviados, array &$resumo): void
    {
        $digest = $this->montarDigestStaff($gruposEnviados);
        $digest = $this->filtrarDestinatariosStaff($digest);
        if ($digest === []) {
            $apenas = $this->emailStaffApenas();
            if ($apenas !== null) {
                $resumo['mensagens'][] = 'Nenhum aviso staff para ' . $apenas . ' nesta execucao.';
            } else {
                $resumo['mensagens'][] = 'Nenhum professor ou coordenador com e-mail para aviso.';
            }
            return;
        }

        $registrosAvisados = [];
        $recentes = $this->enviosStaffRecentes();

        foreach ($digest as $pacote) {
            $email = trim((string)($pacote['email'] ?? ''));
            $emailNorm = strtolower($email);
            $entradas = $pacote['entradas'] ?? [];
            $papeis = $pacote['papeis'] ?? [];
            $papel = (string)($papeis[0] ?? '');
            if ($email === '' || $entradas === [] || $papel === '') {
                continue;
            }

            $chaveRecente = $emailNorm . '|' . $papel;
            if (isset($recentes[$chaveRecente])) {
                $resumo['ignorados']++;
                continue;
            }

            $assunto = $this->montarAssuntoStaffResumo(count($entradas), $papeis);
            $corpo = $this->montarMensagemStaffResumo($entradas, $papeis);

            try {
                $mailer->send([$email], $assunto, $corpo);
                $this->registrarEnvioStaff($email, $papel, count($entradas));
                $recentes[$chaveRecente] = true;
                $resumo['enviados']++;
                foreach ($entradas as $entrada) {
                    $registroId = (int)($entrada['registro_id'] ?? 0);
                    if ($registroId > 0) {
                        $registrosAvisados[$registroId] = true;
                    }
                }
            } catch (Throwable $e) {
                $resumo['falhas']++;
                $resumo['mensagens'][] = 'Falha aviso staff (' . $email . '): ' . $e->getMessage();
            }
        }

        if ($registrosAvisados !== []) {
            if ($this->emailStaffApenas() !== null) {
                $this->marcarStaffPilotoAvisado(array_keys($registrosAvisados));
            } else {
                $this->marcarStaffAvisado(array_keys($registrosAvisados));
            }
        }
    }

    /**
     * Piloto (.env EMAIL_ALARMES_STAFF_APENAS): so envia ao e-mail indicado,
     * com conteudo filtrado pelas disciplinas/cursos dele (sem avisos de terceiros).
     *
     * @param list<array{
     *   email: string,
     *   papeis: list<string>,
     *   entradas: list<array{
     *     nome: string,
     *     matricula: string,
     *     nome_curso: string,
     *     alarmes: list<array<string, mixed>>
     *   }>
     * }> $digest
     * @return list<array{
     *   email: string,
     *   papeis: list<string>,
     *   entradas: list<array{
     *     nome: string,
     *     matricula: string,
     *     nome_curso: string,
     *     alarmes: list<array<string, mixed>>
     *   }>
     * }>
     */
    private function filtrarDestinatariosStaff(array $digest): array
    {
        $apenas = $this->emailStaffApenas();
        if ($apenas === null) {
            return $digest;
        }

        $apenasNorm = strtolower($apenas);
        $filtrado = [];
        foreach ($digest as $pacote) {
            $email = strtolower(trim((string)($pacote['email'] ?? '')));
            if ($email === $apenasNorm) {
                $filtrado[] = $pacote;
            }
        }

        return $filtrado;
    }

    private function emailStaffApenas(): ?string
    {
        $email = trim(Env::get('EMAIL_ALARMES_STAFF_APENAS', ''));
        if ($email === '') {
            $email = trim(Env::get('EMAIL_ALARMES_STAFF_TEST', ''));
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }

        return null;
    }

    private function diaPermitidoParaEnvio(string $tipo): bool
    {
        $diaConfig = $this->configuracaoDiaEnvio($tipo);
        if ($diaConfig === '' || $diaConfig === 'todos' || $diaConfig === 'qualquer') {
            return true;
        }

        $hoje = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $diaSemana = (int)$hoje->format('N');

        $mapa = [
            'segunda' => 1,
            'terca' => 2,
            'terça' => 2,
            'quarta' => 3,
            'quinta' => 4,
            'sexta' => 5,
            'sabado' => 6,
            'sábado' => 6,
            'domingo' => 7,
        ];

        if (isset($mapa[$diaConfig])) {
            return $diaSemana === $mapa[$diaConfig];
        }

        if (ctype_digit($diaConfig)) {
            $numero = (int)$diaConfig;
            return $numero >= 1 && $numero <= 7 && $diaSemana === $numero;
        }

        return true;
    }

    private function configuracaoDiaEnvio(string $tipo): string
    {
        $especifico = strtolower(trim(Env::get(
            $tipo === 'staff' ? 'EMAIL_ALARMES_DIA_STAFF' : 'EMAIL_ALARMES_DIA_ALUNOS',
            ''
        )));
        if ($especifico !== '') {
            return $especifico;
        }

        return strtolower(trim(Env::get('EMAIL_ALARMES_DIA', 'quarta')));
    }

    private function diaPadraoEnvio(string $tipo): string
    {
        return $tipo === 'alunos' ? 'todos' : 'quarta';
    }

    private function rotuloDiaEnvio(string $tipo): string
    {
        $diaConfig = $this->configuracaoDiaEnvio($tipo);
        $rotulos = [
            'segunda' => 'segundas-feiras',
            'terca' => 'terças-feiras',
            'terça' => 'terças-feiras',
            'quarta' => 'quartas-feiras',
            'quinta' => 'quintas-feiras',
            'sexta' => 'sextas-feiras',
            'sabado' => 'sábados',
            'sábado' => 'sábados',
            'domingo' => 'domingos',
        ];

        return $rotulos[$diaConfig] ?? $diaConfig;
    }

    /**
     * @return list<array{
     *   registro_id: int,
     *   aluno_id: int,
     *   curso_id: int,
     *   nome: string,
     *   matricula: string,
     *   email: string,
     *   nome_curso: string,
     *   alarme_ids: list<int>,
     *   alarmes: list<array<string, mixed>>
     * }>
     */
    private function gruposDeEnviosAlunoPendentesStaff(): array
    {
        $piloto = $this->emailStaffApenas() !== null;
        $filtroPiloto = $piloto ? ' AND ae.staff_piloto_avisado_em IS NULL' : '';

        $statement = $this->pdo->query(
            'SELECT ae.id AS registro_id, ae.coleta_id, ae.aluno_id, ae.curso_id,
                    ae.destinatario, ae.alarme_ids,
                    a.nome AS aluno_nome, a.nome_social AS aluno_nome_social,
                    a.matricula, a.email AS aluno_email,
                    c.nome_curso
             FROM alarme_emails ae
             INNER JOIN alunos a ON a.id = ae.aluno_id
             INNER JOIN cursos c ON c.id = ae.curso_id
             WHERE ae.staff_avisado_em IS NULL'
            . $filtroPiloto
            . ' AND NOT EXISTS (
                    SELECT 1
                    FROM alunos_trancados at
                    INNER JOIN coletas col ON col.id = at.coleta_id
                    WHERE at.aluno_id = ae.aluno_id
                      AND at.curso_id = ae.curso_id
                      AND col.id = (SELECT MAX(id) FROM coletas)
                )
             ORDER BY ae.enviado_em ASC'
        );

        $grupos = [];
        foreach ($statement->fetchAll() as $row) {
            $alarmeIds = array_values(array_filter(array_map(
                'intval',
                explode(',', (string)($row['alarme_ids'] ?? ''))
            )));
            if ($alarmeIds === []) {
                continue;
            }

            $alarmes = $this->carregarAlarmesPorIds($alarmeIds);
            if ($alarmes === []) {
                continue;
            }

            $nomeSocial = trim((string)($row['aluno_nome_social'] ?? ''));
            $nome = $nomeSocial !== ''
                ? $nomeSocial
                : trim((string)($row['aluno_nome'] ?? ''));

            $grupos[] = [
                'registro_id' => (int)$row['registro_id'],
                'aluno_id' => (int)$row['aluno_id'],
                'curso_id' => (int)$row['curso_id'],
                'nome' => $nome,
                'matricula' => trim((string)($row['matricula'] ?? '')),
                'email' => trim((string)($row['aluno_email'] ?? '')),
                'nome_curso' => trim((string)($row['nome_curso'] ?? '')),
                'alarme_ids' => $alarmeIds,
                'alarmes' => $alarmes,
            ];
        }

        return $grupos;
    }

    /**
     * @param list<int> $alarmeIds
     * @return list<array<string, mixed>>
     */
    private function carregarAlarmesPorIds(array $alarmeIds): array
    {
        $placeholders = [];
        $params = [];
        foreach ($alarmeIds as $index => $id) {
            $key = 'id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        $statement = $this->pdo->prepare(
            'SELECT al.id, al.tipo, al.severidade, al.mensagem, al.codigo_disciplina, al.disciplina,
                    al.aluno_id, al.curso_id, al.id_turma, t.nome_turma
             FROM alarmes al
             LEFT JOIN turmas t ON t.id_turma = al.id_turma
             WHERE al.id IN (' . implode(', ', $placeholders) . ')
             ORDER BY CASE al.severidade WHEN \'critico\' THEN 0 ELSE 1 END, al.disciplina, al.tipo'
        );
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /**
     * @param list<int> $registroIds
     */
    private function marcarStaffAvisado(array $registroIds): void
    {
        if ($registroIds === []) {
            return;
        }

        $placeholders = [];
        $params = [];
        foreach ($registroIds as $index => $id) {
            $key = 'id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        $statement = $this->pdo->prepare(
            'UPDATE alarme_emails
             SET staff_avisado_em = datetime(\'now\', \'localtime\')
             WHERE id IN (' . implode(', ', $placeholders) . ')
               AND staff_avisado_em IS NULL'
        );
        $statement->execute($params);
    }

    /**
     * Piloto: marca aviso enviado ao destinatario de teste sem fechar aviso geral ao staff.
     *
     * @param list<int> $registroIds
     */
    private function marcarStaffPilotoAvisado(array $registroIds): void
    {
        if ($registroIds === []) {
            return;
        }

        $placeholders = [];
        $params = [];
        foreach ($registroIds as $index => $id) {
            $key = 'id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        $statement = $this->pdo->prepare(
            'UPDATE alarme_emails
             SET staff_piloto_avisado_em = datetime(\'now\', \'localtime\')
             WHERE id IN (' . implode(', ', $placeholders) . ')
               AND staff_piloto_avisado_em IS NULL'
        );
        $statement->execute($params);
    }

    /**
     * Um e-mail por destinatario; professores veem so alarmes das suas disciplinas.
     *
     * @param list<array{
     *   aluno_id: int,
     *   curso_id: int,
     *   nome: string,
     *   matricula: string,
     *   email: string,
     *   nome_curso: string,
     *   alarme_ids: list<int>,
     *   alarmes: list<array<string, mixed>>
     * }> $gruposEnviados
     * @return list<array{
     *   email: string,
     *   papeis: list<string>,
     *   entradas: list<array{
     *     nome: string,
     *     matricula: string,
     *     nome_curso: string,
     *     alarmes: list<array<string, mixed>>
     *   }>
     * }>
     */
    private function montarDigestStaff(array $gruposEnviados): array
    {
        $digest = [];
        $codigos = [];
        $turmas = [];

        foreach ($gruposEnviados as $grupo) {
            foreach ($grupo['alarmes'] as $alarme) {
                $codigo = trim((string)($alarme['codigo_disciplina'] ?? ''));
                if ($codigo !== '') {
                    $codigos[$codigo] = true;
                }
                $idTurma = (int)($alarme['id_turma'] ?? 0);
                if ($idTurma > 0) {
                    $turmas[$idTurma] = true;
                }
            }
        }

        $professoresPorCodigo = $this->mapaProfessoresPorCodigo(array_keys($codigos));
        $professoresPorTurma = $this->mapaProfessoresPorTurma(array_keys($turmas));

        foreach ($gruposEnviados as $grupo) {
            $emailAluno = strtolower(trim((string)($grupo['email'] ?? '')));
            $chaveAluno = (int)$grupo['aluno_id'] . '|' . (int)$grupo['curso_id'];

            foreach ($this->emailsCoordenadoresCurso((int)$grupo['curso_id']) as $emailCoord) {
                if (strtolower($emailCoord) === $emailAluno) {
                    continue;
                }
                $this->adicionarEntradaDigest(
                    $digest,
                    $emailCoord,
                    $chaveAluno,
                    $grupo,
                    $grupo['alarmes'],
                    'coordenador'
                );
            }

            foreach ($grupo['alarmes'] as $alarme) {
                $codigo = trim((string)($alarme['codigo_disciplina'] ?? ''));
                if ($codigo === '') {
                    continue;
                }
                // Professores da turma do aluno; sem turma (ou turma sem e-mail), os do código.
                $idTurma = (int)($alarme['id_turma'] ?? 0);
                $emailsProf = ($idTurma > 0 ? ($professoresPorTurma[$idTurma] ?? []) : [])
                    ?: ($professoresPorCodigo[$codigo] ?? []);
                foreach ($emailsProf as $emailProf) {
                    if (strtolower($emailProf) === $emailAluno) {
                        continue;
                    }
                    $this->adicionarEntradaDigest(
                        $digest,
                        $emailProf,
                        $chaveAluno,
                        $grupo,
                        [$alarme],
                        'professor'
                    );
                }
            }
        }

        $saida = [];
        foreach ($digest as $email => $porPapel) {
            foreach ($porPapel as $papel => $dados) {
                $entradas = array_values($dados['por_aluno']);
                if ($entradas === []) {
                    continue;
                }
                $saida[] = [
                    'email' => $email,
                    'papeis' => [$papel],
                    'entradas' => $entradas,
                ];
            }
        }

        return $saida;
    }

    /**
     * @param array<string, array<string, array{
     *   por_aluno: array<string, array{
     *     nome: string,
     *     matricula: string,
     *     nome_curso: string,
     *     alarmes: list<array<string, mixed>>
     *   }>
     * }>> $digest
     * @param list<array<string, mixed>> $alarmes
     * @param array{
     *   nome: string,
     *   matricula: string,
     *   nome_curso: string,
     *   alarmes: list<array<string, mixed>>
     * } $grupo
     */
    private function adicionarEntradaDigest(
        array &$digest,
        string $email,
        string $chaveAluno,
        array $grupo,
        array $alarmes,
        string $papel
    ): void {
        if ($alarmes === []) {
            return;
        }

        if (!isset($digest[$email][$papel])) {
            $digest[$email][$papel] = [
                'por_aluno' => [],
            ];
        }

        if (!isset($digest[$email][$papel]['por_aluno'][$chaveAluno])) {
            $digest[$email][$papel]['por_aluno'][$chaveAluno] = [
                'registro_id' => (int)($grupo['registro_id'] ?? 0),
                'nome' => $grupo['nome'],
                'matricula' => $grupo['matricula'],
                'nome_curso' => $grupo['nome_curso'],
                'alarmes' => [],
            ];
        }

        $idsExistentes = [];
        foreach ($digest[$email][$papel]['por_aluno'][$chaveAluno]['alarmes'] as $existente) {
            $idsExistentes[(int)($existente['id'] ?? 0)] = true;
        }

        foreach ($alarmes as $alarme) {
            $id = (int)($alarme['id'] ?? 0);
            if ($id > 0 && isset($idsExistentes[$id])) {
                continue;
            }
            $digest[$email][$papel]['por_aluno'][$chaveAluno]['alarmes'][] = $alarme;
            if ($id > 0) {
                $idsExistentes[$id] = true;
            }
        }
    }

    /**
     * @param list<string> $codigos
     * @return array<string, list<string>>
     */
    private function mapaProfessoresPorCodigo(array $codigos): array
    {
        if ($codigos === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($codigos as $index => $codigo) {
            $key = 'codigo_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $codigo;
        }

        $statement = $this->pdo->prepare(
            'SELECT dp.codigo_disciplina,
                    TRIM(COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(p.email), \'\'))) AS email
             FROM disciplina_professores dp
             INNER JOIN professores p ON p.id = dp.professor_id
             LEFT JOIN usuarios u ON u.cpf = p.cpf
             WHERE dp.codigo_disciplina IN (' . implode(', ', $placeholders) . ')
               AND COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(p.email), \'\')) IS NOT NULL'
        );
        $statement->execute($params);

        $mapa = [];
        foreach ($statement->fetchAll() as $row) {
            $codigo = trim((string)($row['codigo_disciplina'] ?? ''));
            $email = trim((string)($row['email'] ?? ''));
            if ($codigo === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $mapa[$codigo][$email] = $email;
        }

        $saida = [];
        foreach ($mapa as $codigo => $emails) {
            $saida[$codigo] = array_values($emails);
        }

        return $saida;
    }

    /**
     * @param list<int> $idsTurma
     * @return array<int, list<string>>
     */
    private function mapaProfessoresPorTurma(array $idsTurma): array
    {
        if ($idsTurma === []) {
            return [];
        }

        $mapa = [];
        // Lotes abaixo do limite de 999 parâmetros do SQLite antigo.
        foreach (array_chunk(array_values($idsTurma), 500) as $lote) {
            $statement = $this->pdo->prepare(
                'SELECT tp.id_turma,
                        TRIM(COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(p.email), \'\'))) AS email
                 FROM turma_professores tp
                 INNER JOIN professores p ON p.id = tp.professor_id
                 LEFT JOIN usuarios u ON u.cpf = p.cpf
                 WHERE tp.id_turma IN (' . implode(', ', array_fill(0, count($lote), '?')) . ')
                   AND COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(p.email), \'\')) IS NOT NULL'
            );
            $statement->execute(array_map('intval', $lote));
            foreach ($statement->fetchAll() as $row) {
                $email = trim((string)($row['email'] ?? ''));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $mapa[(int)$row['id_turma']][$email] = $email;
                }
            }
        }

        return array_map('array_values', $mapa);
    }

    /** Semanas consecutivas exigidas pela regra (Configuracoes -> Alarmes). */
    private function semanasConsecutivas(): int
    {
        return (int)$this->config->getAlarmeConfig()['faltas_semanas_total'];
    }

    /**
     * @param array<string, mixed> $alarme
     */
    private function descreverAlarme(array $alarme, bool $comSeveridade): string
    {
        $tipo = (string)($alarme['tipo'] ?? '');
        $mensagem = trim((string)($alarme['mensagem'] ?? ''));
        $disciplina = trim((string)($alarme['disciplina'] ?? ''));
        $codigo = trim((string)($alarme['codigo_disciplina'] ?? ''));
        $severidade = (string)($alarme['severidade'] ?? '');

        if ($codigo !== '' && $disciplina !== '' && strcasecmp($codigo, $disciplina) !== 0) {
            $contexto = $codigo . ' — ' . $disciplina;
        } elseif ($disciplina !== '') {
            $contexto = $disciplina;
        } elseif ($codigo !== '') {
            $contexto = $codigo;
        } else {
            $contexto = $comSeveridade
                ? 'Curso (sem disciplina específica)'
                : 'No curso, de forma geral';
        }

        $nomeTurma = trim((string)($alarme['nome_turma'] ?? ''));
        if ($comSeveridade && $nomeTurma !== '' && $codigo !== '') {
            $contexto .= ' (' . $nomeTurma . ')';
        }

        $prefixo = '';
        if ($comSeveridade) {
            $prefixo = $severidade === 'critico' ? '[Crítico] ' : '[Alto] ';
        }

        $descricao = match ($tipo) {
            'percentual_baixo' => $comSeveridade
                ? "{$contexto}: frequência abaixo do mínimo"
                    . ($mensagem !== '' ? " — {$mensagem}" : '')
                : "{$contexto}: sua frequência precisa de atenção"
                    . ($mensagem !== '' ? " ({$mensagem})" : ''),
            'faltas_4dias' => $comSeveridade
                ? "{$contexto}: faltas em dias letivos consecutivos"
                    . ($mensagem !== '' ? " — {$mensagem}" : '')
                : "{$contexto}: faltas recentes em dias letivos consecutivos"
                    . ($mensagem !== '' ? " ({$mensagem})" : ''),
            'faltas_3semanas' => $comSeveridade
                ? "{$contexto}: faltas em {$this->semanasConsecutivas()} semanas consecutivas"
                    . ($mensagem !== '' ? " — {$mensagem}" : '')
                : "{$contexto}: faltas em semanas consecutivas"
                    . ($mensagem !== '' ? " ({$mensagem})" : ''),
            default => "{$contexto}"
                . ($mensagem !== '' ? ($comSeveridade ? ": {$mensagem}" : " ({$mensagem})") : ''),
        };

        return $prefixo . $descricao;
    }

    /**
     * Agrupa alunos com alarme critico aberto e inclui todos os alarmes abertos do mesmo curso.
     *
     * @return array<string, array{
     *   aluno_id: int,
     *   curso_id: int,
     *   nome: string,
     *   matricula: string,
     *   email: string,
     *   nome_curso: string,
     *   alarme_ids: list<int>,
     *   alarmes: list<array<string, mixed>>
     * }>
     */
    private function agruparAlarmesParaEnvio(int $coletaId): array
    {
        // Crítico sem e-mail recente neste alarme (email_enviado_em + 14 dias).
        $emailRecente = $this->sqlEmailRecenteDoAlarme('al');
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT al.aluno_id, al.curso_id
             FROM alarmes al
             WHERE al.coleta_id = :coleta_id
               AND al.severidade = \'critico\'
               AND al.visualizado = 0
               AND NOT (' . $emailRecente . ')
               AND NOT EXISTS (
                   SELECT 1
                   FROM alunos_trancados at
                   WHERE at.coleta_id = al.coleta_id
                     AND at.aluno_id = al.aluno_id
                     AND at.curso_id = al.curso_id
               )'
        );
        $statement->execute(['coleta_id' => $coletaId]);

        $chavesCriticas = [];
        foreach ($statement->fetchAll() as $row) {
            $chave = (int)$row['aluno_id'] . '|' . (int)$row['curso_id'];
            $chavesCriticas[$chave] = [
                'aluno_id' => (int)$row['aluno_id'],
                'curso_id' => (int)$row['curso_id'],
            ];
        }

        if ($chavesCriticas === []) {
            return [];
        }

        // Só inclui alarmes deste aluno também sem e-mail recente.
        $statement = $this->pdo->prepare(
            'SELECT al.id, al.tipo, al.severidade, al.mensagem, al.codigo_disciplina, al.disciplina,
                    al.aluno_id, al.curso_id,
                    a.nome AS aluno_nome, a.nome_social AS aluno_nome_social,
                    a.email AS aluno_email, a.matricula,
                    c.nome_curso
             FROM alarmes al
             INNER JOIN alunos a ON a.id = al.aluno_id
             INNER JOIN cursos c ON c.id = al.curso_id
             WHERE al.coleta_id = :coleta_id
               AND al.visualizado = 0
               AND NOT (' . $emailRecente . ')
               AND NOT EXISTS (
                   SELECT 1
                   FROM alunos_trancados at
                   WHERE at.coleta_id = al.coleta_id
                     AND at.aluno_id = al.aluno_id
                     AND at.curso_id = al.curso_id
               )
             ORDER BY al.aluno_id, al.curso_id,
                      CASE al.severidade WHEN \'critico\' THEN 0 ELSE 1 END,
                      al.disciplina, al.tipo'
        );
        $statement->execute(['coleta_id' => $coletaId]);

        $grupos = [];
        foreach ($statement->fetchAll() as $row) {
            $alunoId = (int)$row['aluno_id'];
            $cursoId = (int)$row['curso_id'];
            $chave = $alunoId . '|' . $cursoId;

            if (!isset($chavesCriticas[$chave])) {
                continue;
            }

            if (!isset($grupos[$chave])) {
                $nomeSocial = trim((string)($row['aluno_nome_social'] ?? ''));
                $nome = $nomeSocial !== ''
                    ? $nomeSocial
                    : trim((string)($row['aluno_nome'] ?? ''));

                $grupos[$chave] = [
                    'aluno_id' => $alunoId,
                    'curso_id' => $cursoId,
                    'nome' => $nome,
                    'matricula' => trim((string)($row['matricula'] ?? '')),
                    'email' => trim((string)($row['aluno_email'] ?? '')),
                    'nome_curso' => trim((string)($row['nome_curso'] ?? '')),
                    'alarme_ids' => [],
                    'alarmes' => [],
                ];
            }

            $grupos[$chave]['alarme_ids'][] = (int)$row['id'];
            $grupos[$chave]['alarmes'][] = $row;
        }

        return $grupos;
    }

    /**
     * @return list<string>
     */
    private function emailsCoordenadoresCurso(int $cursoId): array
    {
        if ($cursoId <= 0) {
            return [];
        }

        $emailsInstitucionais = $this->cursoCoordenacao->emailsCoordenacaoCurso($cursoId);
        if ($emailsInstitucionais !== []) {
            return $emailsInstitucionais;
        }

        $statement = $this->pdo->prepare(
            'SELECT DISTINCT TRIM(u.email) AS email
             FROM usuario_cursos uc
             INNER JOIN usuarios u ON u.id = uc.usuario_id
             WHERE uc.curso_id = :curso_id
               AND u.perfil = \'coordenador_curso\'
               AND u.ativo = 1
               AND u.email IS NOT NULL
               AND TRIM(u.email) != \'\''
        );
        $statement->execute(['curso_id' => $cursoId]);

        return $this->filtrarEmailsValidos($statement->fetchAll());
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function filtrarEmailsValidos(array $rows): array
    {
        $emails = [];
        foreach ($rows as $row) {
            $email = trim((string)($row['email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[$email] = true;
            }
        }

        return array_keys($emails);
    }

    /**
     * Destinatarios staff que ja receberam aviso na janela de 7 dias (por e-mail + papel).
     *
     * @return array<string, true> chave "email|papel"
     */
    private function enviosStaffRecentes(): array
    {
        $dias = (int)self::INTERVALO_DIAS;
        $statement = $this->pdo->query(
            "SELECT destinatario, papel
             FROM staff_alarme_emails
             WHERE datetime(enviado_em) >= datetime('now', 'localtime', '-{$dias} days')"
        );

        $chaves = [];
        foreach ($statement->fetchAll() as $row) {
            $email = strtolower(trim((string)($row['destinatario'] ?? '')));
            $papel = trim((string)($row['papel'] ?? ''));
            if ($email !== '' && $papel !== '') {
                $chaves[$email . '|' . $papel] = true;
            }
        }

        return $chaves;
    }

    /**
     * @param list<string> $papeis
     */
    private function registrarEnvioStaff(string $destinatario, string $papel, int $totalAlunos): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO staff_alarme_emails (
                destinatario, papel, total_alunos, enviado_em
             ) VALUES (
                :destinatario, :papel, :total_alunos, datetime(\'now\', \'localtime\')
             )'
        );
        $statement->execute([
            'destinatario' => $destinatario,
            'papel' => $papel,
            'total_alunos' => $totalAlunos,
        ]);
    }

    /**
     * Explica por que o e-mail automático de alarme crítico ainda não saiu.
     * Só retorna entrada para quem tem crítico aberto e ainda não foi enviado
     * (ou está bloqueado pelas mesmas regras de processarAlunos).
     *
     * @param list<array{aluno_id: int, curso_id: int, email: string}> $candidatos
     * @return array<string, string> chave "aluno_id|curso_id" => motivo
     */
    public function motivosNaoEnvioCritico(int $coletaId, array $candidatos): array
    {
        if ($candidatos === []) {
            return [];
        }

        $motivos = [];

        if (!$this->config->permiteEnvioEmail()) {
            $texto = 'Envio bloqueado neste ambiente (EMAIL_SEND=false).';
            foreach ($candidatos as $c) {
                $motivos[$this->chaveAlunoCurso($c)] = $texto;
            }
            return $motivos;
        }

        $emailConfig = $this->config->getEmailConfig();
        if (empty($emailConfig['alarmes_alunos_enabled'])) {
            $texto = 'Envio automático de alarmes aos alunos desligado na configuração.';
            foreach ($candidatos as $c) {
                $motivos[$this->chaveAlunoCurso($c)] = $texto;
            }
            return $motivos;
        }

        $trancados = $this->mapaTrancadosColeta($coletaId);
        $enviosColeta = $this->enviosNestaColeta($coletaId);
        $avisadosRecentes = $this->criticosJaAvisados($coletaId);
        $diasReenvio = self::DIAS_REENVIO_ALUNO;

        foreach ($candidatos as $c) {
            $chave = $this->chaveAlunoCurso($c);
            $email = strtolower(trim((string)($c['email'] ?? '')));

            if (isset($trancados[$chave])) {
                $motivos[$chave] = 'Aluno trancado — e-mail automático não é enviado.';
                continue;
            }

            if (isset($avisadosRecentes[$chave])) {
                $motivos[$chave] = 'E-mail automático já enviado neste alarme em '
                    . $this->formatarDataEnvio($avisadosRecentes[$chave])
                    . '; outro só sai após ' . $diasReenvio
                    . ' dias desse e-mail, se o alarme continuar.';
                continue;
            }

            if (isset($enviosColeta[$chave])) {
                $motivos[$chave] = 'E-mail automático já registrado nesta coleta em '
                    . $this->formatarDataEnvio($enviosColeta[$chave])
                    . '.';
                continue;
            }

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $motivos[$chave] = 'Sem e-mail válido no cadastro do aluno.';
                continue;
            }

            $motivos[$chave] = 'Elegível — aguardando a próxima execução do envio automático.';
        }

        return $motivos;
    }

    /**
     * Mesmas regras de motivosNaoEnvioCritico, sem EMAIL_SEND / interruptor
     * (para depuração quando o ambiente local não envia).
     *
     * @param list<array{aluno_id: int, curso_id: int, email: string}> $candidatos
     * @return array<string, string>
     */
    private function motivosElegibilidadeSemTravaAmbiente(int $coletaId, array $candidatos): array
    {
        $motivos = [];
        $trancados = $this->mapaTrancadosColeta($coletaId);
        $enviosColeta = $this->enviosNestaColeta($coletaId);
        $avisadosRecentes = $this->criticosJaAvisados($coletaId);
        $diasReenvio = self::DIAS_REENVIO_ALUNO;

        foreach ($candidatos as $c) {
            $chave = $this->chaveAlunoCurso($c);
            $email = strtolower(trim((string)($c['email'] ?? '')));

            if (isset($trancados[$chave])) {
                $motivos[$chave] = 'Aluno trancado — e-mail automático não é enviado.';
                continue;
            }

            if (isset($avisadosRecentes[$chave])) {
                $motivos[$chave] = 'E-mail automático já enviado neste alarme em '
                    . $this->formatarDataEnvio($avisadosRecentes[$chave])
                    . '; outro só sai após ' . $diasReenvio
                    . ' dias desse e-mail, se o alarme continuar.';
                continue;
            }

            if (isset($enviosColeta[$chave])) {
                $motivos[$chave] = 'E-mail automático já registrado nesta coleta em '
                    . $this->formatarDataEnvio($enviosColeta[$chave])
                    . '.';
                continue;
            }

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $motivos[$chave] = 'Sem e-mail válido no cadastro do aluno.';
                continue;
            }

            $motivos[$chave] = 'Elegível — processarAlunos enviaria neste momento.';
        }

        return $motivos;
    }

    /**
     * Alunos/curso cujos críticos abertos já foram avisados há menos de
     * DIAS_REENVIO_ALUNO dias (chave "aluno|curso" => email_enviado_em).
     *
     * @return array<string, string>
     */
    private function criticosJaAvisados(int $coletaId): array
    {
        $emailRecente = $this->sqlEmailRecenteDoAlarme('alarmes');
        $statement = $this->pdo->prepare(
            'SELECT aluno_id, curso_id, MAX(email_enviado_em) AS enviado,
                    SUM(CASE WHEN NOT (' . $emailRecente . ') THEN 1 ELSE 0 END) AS pendentes
             FROM alarmes
             WHERE coleta_id = :coleta_id
               AND severidade = \'critico\'
               AND visualizado = 0
             GROUP BY aluno_id, curso_id'
        );
        $statement->execute(['coleta_id' => $coletaId]);

        $saida = [];
        foreach ($statement->fetchAll() as $row) {
            if ((int)$row['pendentes'] === 0 && $row['enviado'] !== null) {
                $saida[(int)$row['aluno_id'] . '|' . (int)$row['curso_id']] = (string)$row['enviado'];
            }
        }

        return $saida;
    }

    /**
     * E-mail deste alarme ainda recente: email_enviado_em nos últimos
     * DIAS_REENVIO_ALUNO dias. Não usa aviso global ao aluno; o alarme
     * não precisa sumir para reenviar depois do prazo.
     */
    private function sqlEmailRecenteDoAlarme(string $alias = 'al'): string
    {
        $dias = (int)self::DIAS_REENVIO_ALUNO;

        return '(' . $alias . '.email_enviado_em IS NOT NULL'
            . ' AND date(' . $alias . '.email_enviado_em)'
            . ' > date(\'now\', \'localtime\', \'-' . $dias . ' days\'))';
    }

    /**
     * @param array{aluno_id?: int, curso_id?: int} $c
     */
    private function chaveAlunoCurso(array $c): string
    {
        return (int)($c['aluno_id'] ?? 0) . '|' . (int)($c['curso_id'] ?? 0);
    }

    private function formatarDataEnvio(string $enviadoEm): string
    {
        $ts = strtotime($enviadoEm);
        if ($ts === false) {
            return $enviadoEm;
        }

        return date('d/m/Y H:i', $ts);
    }

    /**
     * @return array<string, true> chave aluno|curso
     */
    private function mapaTrancadosColeta(int $coletaId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT aluno_id, curso_id
             FROM alunos_trancados
             WHERE coleta_id = :coleta_id'
        );
        $statement->execute(['coleta_id' => $coletaId]);

        $mapa = [];
        foreach ($statement->fetchAll() as $row) {
            $mapa[(int)$row['aluno_id'] . '|' . (int)$row['curso_id']] = true;
        }

        return $mapa;
    }

    /**
     * @return array<string, string> chave aluno|curso => enviado_em
     */
    private function enviosNestaColeta(int $coletaId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT aluno_id, curso_id, enviado_em
             FROM alarme_emails
             WHERE coleta_id = :coleta_id'
        );
        $statement->execute(['coleta_id' => $coletaId]);

        $mapa = [];
        foreach ($statement->fetchAll() as $row) {
            $mapa[(int)$row['aluno_id'] . '|' . (int)$row['curso_id']] = (string)$row['enviado_em'];
        }

        return $mapa;
    }

    /**
     * Alunos e endereços que já receberam e-mail automático na janela de 7 dias.
     *
     * @return array{alunos: array<int, true>, emails: array<string, true>}
     */
    private function enviosRecentes(): array
    {
        $detalhe = $this->enviosRecentesDetalhados();

        return [
            'alunos' => array_fill_keys(array_keys($detalhe['alunos']), true),
            'emails' => array_fill_keys(array_keys($detalhe['emails']), true),
        ];
    }

    /**
     * @return array{
     *   alunos: array<int, string>,
     *   emails: array<string, string>
     * }
     */
    private function enviosRecentesDetalhados(): array
    {
        $dias = (int)self::INTERVALO_DIAS;
        $statement = $this->pdo->query(
            "SELECT aluno_id, destinatario, enviado_em
             FROM alarme_emails
             WHERE datetime(enviado_em) >= datetime('now', 'localtime', '-{$dias} days')
             ORDER BY datetime(enviado_em) DESC"
        );

        $alunos = [];
        $emails = [];
        foreach ($statement->fetchAll() as $row) {
            $alunoId = (int)$row['aluno_id'];
            $enviadoEm = (string)($row['enviado_em'] ?? '');
            if ($alunoId > 0 && !isset($alunos[$alunoId])) {
                $alunos[$alunoId] = $enviadoEm;
            }
            $email = strtolower(trim((string)($row['destinatario'] ?? '')));
            if ($email !== '' && !isset($emails[$email])) {
                $emails[$email] = $enviadoEm;
            }
        }

        return [
            'alunos' => $alunos,
            'emails' => $emails,
        ];
    }

    /**
     * @param array{
     *   aluno_id: int,
     *   curso_id: int,
     *   alarme_ids: list<int>
     * } $grupo
     */
    private function registrarEnvio(
        int $coletaId,
        array $grupo,
        string $destinatario,
        ?int $usuarioId = null
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO alarme_emails (
                coleta_id, aluno_id, curso_id, destinatario, alarme_ids, enviado_em
             ) VALUES (
                :coleta_id, :aluno_id, :curso_id, :destinatario, :alarme_ids, datetime(\'now\', \'localtime\')
             )
             ON CONFLICT(coleta_id, aluno_id, curso_id) DO UPDATE SET
                destinatario = excluded.destinatario,
                alarme_ids = excluded.alarme_ids,
                enviado_em = excluded.enviado_em'
        );
        $statement->execute([
            'coleta_id' => $coletaId,
            'aluno_id' => (int)$grupo['aluno_id'],
            'curso_id' => (int)$grupo['curso_id'],
            'destinatario' => $destinatario,
            'alarme_ids' => implode(',', array_map('strval', $grupo['alarme_ids'])),
        ]);

        // O envio também é um contato (registro permanente, fora da limpeza de coletas).
        $envio = $this->pdo->prepare(
            'SELECT id FROM alarme_emails WHERE coleta_id = :coleta_id AND aluno_id = :aluno_id AND curso_id = :curso_id'
        );
        $envio->execute([
            'coleta_id' => $coletaId,
            'aluno_id' => (int)$grupo['aluno_id'],
            'curso_id' => (int)$grupo['curso_id'],
        ]);
        $alarmeEmailId = (int)$envio->fetchColumn();
        // Cada e-mail enviado é um contato. alarme_emails guarda um envio por coleta: se já
        // houve outro e-mail nesta coleta (automático e depois o botão, por exemplo), o
        // contato anterior fica como estava (data, canal e alarmes) e passa o vínculo ao novo.
        $this->pdo->prepare('UPDATE contatos_aluno SET alarme_email_id = NULL WHERE alarme_email_id = :id')
            ->execute(['id' => $alarmeEmailId]);
        $manual = $usuarioId !== null && $usuarioId > 0;
        $hojeSp = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))
            ->format('Y-m-d');
        (new ContatoRepository($this->pdo))->registrar([
            'aluno_id' => (int)$grupo['aluno_id'],
            'curso_id' => (int)$grupo['curso_id'],
            'data_contato' => $hojeSp,
            // Clique na tela (com usuário) conta como e-mail da equipe na eficácia.
            // Pipeline automático continua como email_automatico (grupo de comparação).
            'canal' => $manual ? 'email' : self::CONTATO_AUTOMATICO,
            'origem' => $manual ? 'manual' : 'automatico',
            'registrado_por' => $usuarioId,
            'alarme_email_id' => $alarmeEmailId,
            'coleta_id' => $coletaId,
            'alarme_ids' => array_map('intval', $grupo['alarme_ids'] ?? []),
        ]);
    }

    /**
     * Repara contatos ausentes/desatualizados a partir de alarme_emails
     * (ex.: e-mail marcado no alarme sem linha nova em contatos_aluno).
     *
     * @return array{corrigidos: int, linhas: list<string>}
     */
    public function sincronizarContatosDeEmails(?string $filtro = null): array
    {
        $params = [];
        $whereFiltro = '';
        $filtroNorm = $filtro !== null ? trim($filtro) : '';
        if ($filtroNorm !== '') {
            $whereFiltro = ' AND (
                CAST(ae.aluno_id AS TEXT) = :filtro
                OR a.matricula = :filtro
                OR lower(a.email) = lower(:filtro)
                OR a.nome LIKE :filtro_like
                OR IFNULL(a.nome_social, \'\') LIKE :filtro_like
            )';
            $params['filtro'] = $filtroNorm;
            $params['filtro_like'] = '%' . $filtroNorm . '%';
        }

        $statement = $this->pdo->prepare(
            'SELECT ae.id AS alarme_email_id, ae.coleta_id, ae.aluno_id, ae.curso_id,
                    ae.alarme_ids, ae.enviado_em, substr(ae.enviado_em, 1, 10) AS data_envio,
                    a.nome AS aluno_nome, a.matricula,
                    c.id AS contato_id, c.data_contato AS contato_data
             FROM alarme_emails ae
             INNER JOIN alunos a ON a.id = ae.aluno_id
             LEFT JOIN contatos_aluno c ON c.alarme_email_id = ae.id
             WHERE (
                    c.id IS NULL
                    OR c.data_contato IS NULL
                    OR c.data_contato < substr(ae.enviado_em, 1, 10)
             )'
            . $whereFiltro
            . ' ORDER BY ae.enviado_em DESC'
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();

        $repo = new ContatoRepository($this->pdo);
        $corrigidos = 0;
        $linhas = [];
        foreach ($rows as $row) {
            $alarmeIds = [];
            foreach (preg_split('/\s*,\s*/', trim((string)($row['alarme_ids'] ?? ''))) as $idRaw) {
                $id = (int)$idRaw;
                if ($id > 0) {
                    $alarmeIds[] = $id;
                }
            }
            $repo->registrar([
                'aluno_id' => (int)$row['aluno_id'],
                'curso_id' => (int)$row['curso_id'],
                'data_contato' => (string)$row['data_envio'],
                'canal' => self::CONTATO_AUTOMATICO,
                'origem' => 'automatico',
                'alarme_email_id' => (int)$row['alarme_email_id'],
                'coleta_id' => (int)$row['coleta_id'],
                'alarme_ids' => $alarmeIds,
            ]);
            $corrigidos++;
            $antes = $row['contato_id'] !== null
                ? 'contato#' . $row['contato_id'] . ' data=' . ($row['contato_data'] ?? '?')
                : 'sem contato';
            $linhas[] = sprintf(
                'OK %s matrícula %s | alarme_email #%s enviado %s | %s → data %s',
                trim((string)$row['aluno_nome']),
                trim((string)$row['matricula']),
                (string)$row['alarme_email_id'],
                (string)$row['enviado_em'],
                $antes,
                (string)$row['data_envio']
            );
        }

        return ['corrigidos' => $corrigidos, 'linhas' => $linhas];
    }

    /**
     * Marca os alarmes que o e-mail incluiu. Não encerra o caso: o alarme segue
     * aberto (a equipe acompanha); novo e-mail após DIAS_REENVIO_ALUNO dias
     * do e-mail daquele alarme, se continuar.
     *
     * @param list<int> $alarmeIds
     */
    private function marcarAlarmesEnviados(array $alarmeIds): void
    {
        if ($alarmeIds === []) {
            return;
        }

        $placeholders = [];
        $params = [];
        foreach ($alarmeIds as $index => $id) {
            $key = 'id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        $statement = $this->pdo->prepare(
            'UPDATE alarmes
             SET email_enviado_em = datetime(\'now\', \'localtime\')
             WHERE id IN (' . implode(', ', $placeholders) . ')'
        );
        $statement->execute($params);
    }

    /**
     * Diagnóstico do envio automático aos alunos (não envia nada).
     * Opcional: filtrar por matrícula, e-mail, nome ou aluno_id.
     *
     * @return array{
     *   coleta_id: int|null,
     *   hoje: string,
     *   limite_reenvio: string,
     *   dias_reenvio: int,
     *   email_send: bool,
     *   alarmes_alunos_enabled: bool,
     *   smtp_configurado: bool,
     *   total_grupos_elegiveis: int,
     *   linhas: list<string>
     * }
     */
    public function diagnosticarEnvioAlunos(?int $coletaId = null, ?string $filtro = null): array
    {
        $dias = (int)self::DIAS_REENVIO_ALUNO;
        $hoje = (string)$this->pdo->query("SELECT date('now', 'localtime')")->fetchColumn();
        $limite = (string)$this->pdo->query(
            "SELECT date('now', 'localtime', '-{$dias} days')"
        )->fetchColumn();

        $emailConfig = $this->config->getEmailConfig();
        $emailSend = $this->config->permiteEnvioEmail();
        $alunosOn = !empty($emailConfig['alarmes_alunos_enabled']);
        $smtpOk = $this->config->isEmailConfigured();

        $saida = [
            'coleta_id' => null,
            'hoje' => $hoje,
            'limite_reenvio' => $limite,
            'dias_reenvio' => $dias,
            'email_send' => $emailSend,
            'alarmes_alunos_enabled' => $alunosOn,
            'smtp_configurado' => $smtpOk,
            'total_grupos_elegiveis' => 0,
            'linhas' => [],
        ];

        $coleta = $coletaId !== null
            ? ['id' => $coletaId]
            : $this->analytics->ultimaColeta();
        if ($coleta === null) {
            $saida['linhas'][] = 'Nenhuma coleta completa encontrada.';
            return $saida;
        }
        $coletaId = (int)$coleta['id'];
        $saida['coleta_id'] = $coletaId;

        $saida['linhas'][] = "Coleta {$coletaId} | hoje={$hoje} | reenvio se e-mail ≤ {$limite} (após {$dias} dias)";
        $saida['linhas'][] = 'EMAIL_SEND=' . ($emailSend ? 'true' : 'false')
            . ' | alarmes_alunos=' . ($alunosOn ? 'on' : 'off')
            . ' | smtp=' . ($smtpOk ? 'ok' : 'incompleto');

        $filtroNorm = $filtro !== null ? trim($filtro) : '';
        $params = ['coleta_id' => $coletaId];
        $whereFiltro = '';
        if ($filtroNorm !== '') {
            $whereFiltro = ' AND (
                CAST(al.aluno_id AS TEXT) = :filtro
                OR a.matricula = :filtro
                OR lower(a.email) = lower(:filtro)
                OR a.nome LIKE :filtro_like
                OR IFNULL(a.nome_social, \'\') LIKE :filtro_like
            )';
            $params['filtro'] = $filtroNorm;
            $params['filtro_like'] = '%' . $filtroNorm . '%';
        }

        $emailRecente = $this->sqlEmailRecenteDoAlarme('al');
        $statement = $this->pdo->prepare(
            'SELECT al.id, al.aluno_id, al.curso_id, al.codigo_disciplina, al.disciplina,
                    al.tipo, al.severidade, al.visualizado, al.gerado_em, al.email_enviado_em,
                    a.nome AS aluno_nome, a.matricula, a.email AS aluno_email,
                    c.nome_curso,
                    CASE WHEN ' . $emailRecente . ' THEN 1 ELSE 0 END AS email_recente,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM alunos_trancados at
                        WHERE at.coleta_id = al.coleta_id
                          AND at.aluno_id = al.aluno_id
                          AND at.curso_id = al.curso_id
                    ) THEN 1 ELSE 0 END AS trancado
             FROM alarmes al
             INNER JOIN alunos a ON a.id = al.aluno_id
             INNER JOIN cursos c ON c.id = al.curso_id
             WHERE al.coleta_id = :coleta_id
               AND al.severidade = \'critico\'
               AND al.visualizado = 0'
            . $whereFiltro
            . ' ORDER BY a.nome, al.curso_id, al.codigo_disciplina, al.tipo'
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();

        if ($rows === []) {
            $saida['linhas'][] = $filtroNorm !== ''
                ? "Nenhum alarme crítico aberto para o filtro \"{$filtroNorm}\"."
                : 'Nenhum alarme crítico aberto (visualizado=0) nesta coleta.';
            return $saida;
        }

        $grupos = $this->agruparAlarmesParaEnvio($coletaId);
        $saida['total_grupos_elegiveis'] = count($grupos);
        $chavesGrupo = [];
        foreach ($grupos as $g) {
            $chavesGrupo[(int)$g['aluno_id'] . '|' . (int)$g['curso_id']] = true;
        }

        $candidatos = [];
        $vistos = [];
        foreach ($rows as $row) {
            $chave = (int)$row['aluno_id'] . '|' . (int)$row['curso_id'];
            if (isset($vistos[$chave])) {
                continue;
            }
            $vistos[$chave] = true;
            $candidatos[] = [
                'aluno_id' => (int)$row['aluno_id'],
                'curso_id' => (int)$row['curso_id'],
                'email' => (string)$row['aluno_email'],
            ];
        }
        $motivos = $this->motivosNaoEnvioCritico($coletaId, $candidatos);
        // Com EMAIL_SEND=false o motivo global esconde o resto; recalcula só as
        // regras de elegibilidade (trancado / 14 dias / coleta / e-mail válido).
        $motivosSeEnvioLigado = $this->motivosElegibilidadeSemTravaAmbiente($coletaId, $candidatos);

        $porGrupo = [];
        foreach ($rows as $row) {
            $chave = (int)$row['aluno_id'] . '|' . (int)$row['curso_id'];
            $porGrupo[$chave][] = $row;
        }

        foreach ($porGrupo as $chave => $alarmes) {
            $primeiro = $alarmes[0];
            $nome = trim((string)$primeiro['aluno_nome']);
            $matricula = trim((string)$primeiro['matricula']);
            $email = trim((string)$primeiro['aluno_email']);
            $curso = trim((string)$primeiro['nome_curso']);
            $noGrupo = isset($chavesGrupo[$chave]);
            $motivo = $motivos[$chave] ?? '(sem motivo)';
            $motivoDados = $motivosSeEnvioLigado[$chave] ?? '(sem motivo)';

            $saida['linhas'][] = '';
            $saida['linhas'][] = "=== {$nome} | matrícula {$matricula} | aluno_id={$primeiro['aluno_id']} curso_id={$primeiro['curso_id']}";
            $saida['linhas'][] = "    curso: {$curso}";
            $saida['linhas'][] = "    e-mail cadastro: {$email}";
            $saida['linhas'][] = '    entra em agruparAlarmesParaEnvio? ' . ($noGrupo ? 'SIM' : 'NÃO');
            $saida['linhas'][] = "    motivoNaoEnvio: {$motivo}";
            if ($motivo !== $motivoDados) {
                $saida['linhas'][] = "    se EMAIL_SEND+interruptor ok: {$motivoDados}";
            }

            foreach ($alarmes as $al) {
                $cod = (string)$al['codigo_disciplina'];
                $enviado = $al['email_enviado_em'] !== null && $al['email_enviado_em'] !== ''
                    ? (string)$al['email_enviado_em']
                    : '(nunca)';
                $recente = (int)$al['email_recente'] === 1 ? 'SIM (<14d → bloqueia)' : 'NÃO (ok reenviar)';
                $trancado = (int)$al['trancado'] === 1 ? 'SIM' : 'não';
                $elegivelAlarme = (int)$al['email_recente'] === 0 && (int)$al['trancado'] === 0;

                $saida['linhas'][] = sprintf(
                    '    - alarme #%s %s | %s | gerado=%s | email_enviado_em=%s | recente=%s | trancado=%s | elegível_alarme=%s',
                    (string)$al['id'],
                    $cod,
                    (string)$al['tipo'],
                    (string)$al['gerado_em'],
                    $enviado,
                    $recente,
                    $trancado,
                    $elegivelAlarme ? 'SIM' : 'NÃO'
                );
            }
        }

        $saida['linhas'][] = '';
        $saida['linhas'][] = "Total de grupos que processarAlunos tentaria enviar agora: {$saida['total_grupos_elegiveis']}";
        if (!$emailSend) {
            $saida['linhas'][] = 'Obs.: processarAlunos aborta no início por EMAIL_SEND=false (mesmo com elegíveis).';
        } elseif (!$alunosOn) {
            $saida['linhas'][] = 'Obs.: processarAlunos aborta porque alarmes_alunos está desligado.';
        }

        if ($filtroNorm !== '') {
            $saida['linhas'][] = '';
            $saida['linhas'][] = '--- alarme_emails (últimos 8) ---';
            $stEmail = $this->pdo->prepare(
                'SELECT ae.id, ae.coleta_id, ae.aluno_id, ae.curso_id, ae.enviado_em, ae.alarme_ids
                 FROM alarme_emails ae
                 INNER JOIN alunos a ON a.id = ae.aluno_id
                 WHERE CAST(ae.aluno_id AS TEXT) = :filtro
                    OR a.matricula = :filtro
                    OR lower(a.email) = lower(:filtro)
                    OR a.nome LIKE :filtro_like
                    OR IFNULL(a.nome_social, \'\') LIKE :filtro_like
                 ORDER BY datetime(ae.enviado_em) DESC
                 LIMIT 8'
            );
            $stEmail->execute([
                'filtro' => $filtroNorm,
                'filtro_like' => '%' . $filtroNorm . '%',
            ]);
            $emails = $stEmail->fetchAll();
            if ($emails === []) {
                $saida['linhas'][] = '(nenhum)';
            }
            foreach ($emails as $e) {
                $saida['linhas'][] = sprintf(
                    '  email#%s coleta=%s aluno=%s curso=%s em=%s alarmes=%s',
                    (string)$e['id'],
                    (string)$e['coleta_id'],
                    (string)$e['aluno_id'],
                    (string)$e['curso_id'],
                    (string)$e['enviado_em'],
                    (string)($e['alarme_ids'] ?? '')
                );
            }

            $saida['linhas'][] = '--- contatos_aluno e-mail (últimos 8) ---';
            $stCt = $this->pdo->prepare(
                'SELECT c.id, c.aluno_id, c.curso_id, c.data_contato, c.canal, c.origem,
                        c.alarme_email_id, c.coleta_id
                 FROM contatos_aluno c
                 INNER JOIN alunos a ON a.id = c.aluno_id
                 WHERE (CAST(c.aluno_id AS TEXT) = :filtro
                    OR a.matricula = :filtro
                    OR lower(a.email) = lower(:filtro)
                    OR a.nome LIKE :filtro_like
                    OR IFNULL(a.nome_social, \'\') LIKE :filtro_like)
                   AND c.canal IN (\'email\', \'email_automatico\')
                 ORDER BY c.data_contato DESC, c.id DESC
                 LIMIT 8'
            );
            $stCt->execute([
                'filtro' => $filtroNorm,
                'filtro_like' => '%' . $filtroNorm . '%',
            ]);
            $cts = $stCt->fetchAll();
            if ($cts === []) {
                $saida['linhas'][] = '(nenhum)';
            }
            foreach ($cts as $c) {
                $saida['linhas'][] = sprintf(
                    '  contato#%s aluno=%s curso=%s data=%s canal=%s origem=%s alarme_email_id=%s coleta=%s',
                    (string)$c['id'],
                    (string)$c['aluno_id'],
                    (string)$c['curso_id'],
                    (string)$c['data_contato'],
                    (string)$c['canal'],
                    (string)$c['origem'],
                    (string)($c['alarme_email_id'] ?? 'null'),
                    (string)($c['coleta_id'] ?? 'null')
                );
            }
        }

        return $saida;
    }

    /**
     * @return array{short_name: string, full_name: string}
     */
    private function stringsApp(): array
    {
        /** @var array{short_name: string, full_name: string} $strings */
        $strings = require dirname(__DIR__) . '/Strings/app.php';

        return $strings;
    }
}
