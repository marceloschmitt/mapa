<?php
declare(strict_types=1);

namespace Mapa\Controllers;

use Mapa\Core\Controller;
use Mapa\Core\Session;
use Mapa\Models\AcompanhamentoRepository;
use Mapa\Models\AnalyticsRepository;
use Mapa\Models\ResultadosRepository;

/**
 * Resultados por curso (só administrador): por aluno com alarme crítico, o que a
 * equipe fez (contato e rapidez), se o aluno voltou e se manteve, e como terminou o
 * semestre; ao escolher um curso, as disciplinas dele. Como apoio, os episódios de
 * alarme por tipo (resolvidos, recaídas, ações até resolver).
 *
 * Os números saem da mesma análise da tela Eficácia dos alarmes
 * (python/gerar_efeito_contatos.py), que também atualiza os episódios.
 */
class ResultadosController extends Controller
{
    public function index(): void
    {
        $this->requireAdmin();

        $execucao = (new AcompanhamentoRepository())->ultimaExecucao();
        $cursos = (new AnalyticsRepository())->listarCursos(null);
        $cursoId = (int)($_GET['curso'] ?? 0);
        $curso = null;
        foreach ($cursos as $item) {
            if ((int)$item['id'] === $cursoId) {
                $curso = $item;
                break;
            }
        }

        $dados = [
            'execucao' => $execucao,
            'cursos' => $cursos,
            'curso' => $curso,
            'minAlunos' => ResultadosRepository::MIN_ALUNOS,
            'sucesso' => Session::flash('sucesso'),
            'erro' => Session::flash('erro'),
        ];
        if ($execucao === null) {
            $dados['erro'] = $dados['erro'] ?? 'Nenhuma análise gerada ainda. Use o botão “Gerar análise”.';
            $this->render('resultados/index', $dados);

            return;
        }

        $repo = new ResultadosRepository();
        $execucaoId = (int)$execucao['id'];
        $inicio = (string)$execucao['data_inicio'];
        $this->render('resultados/index', $dados + [
            'porCurso' => $repo->porCurso($execucaoId, $inicio),
            'disciplinas' => $curso !== null ? $repo->porDisciplina($execucaoId, $inicio, (int)$curso['id']) : [],
            'referencia' => $repo->referencia(),
            'alarmes' => $repo->alarmesPorTipo($curso !== null ? [(int)$curso['id']] : null),
        ]);
    }

    public function gerar(): void
    {
        $this->requireAdmin();
        $erro = $this->iniciarScriptPython('gerar_efeito_contatos.py', 'efeito_contatos.log');
        Session::flash(
            $erro !== null ? 'erro' : 'sucesso',
            $erro ?? 'Análise iniciada. Acompanhe em data/efeito_contatos.log e atualize a página em alguns instantes.'
        );
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->redirect('/resultados');
    }
}
