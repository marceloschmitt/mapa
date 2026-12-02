<?php

use Mapa\Core\View;
use Mapa\Models\ResultadosRepository as Repo;

$execucao = $execucao ?? null;
$cursos = $cursos ?? [];
$curso = $curso ?? null;
$porCurso = $porCurso ?? null;
$disciplinas = $disciplinas ?? [];
$referencia = $referencia ?? null;
$alarmes = $alarmes ?? null;
$minAlunos = (int)($minAlunos ?? Repo::MIN_ALUNOS);

$e = static fn(string $texto): string => htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
$num = static fn(int $valor): string => number_format($valor, 0, ',', '.');
$dataLonga = static function (?string $valor): string {
    $ts = strtotime((string)$valor);

    return $ts !== false ? date('d/m/Y', $ts) : '';
};
$porCem = static fn(?float $valor): string => $valor === null ? '—' : number_format($valor, 0, ',', '.');
$rotulosTipo = [
    'percentual_baixo' => 'Frequência baixa',
    'faltas_3semanas' => '3 semanas sem aparecer',
    'faltas_4dias' => 'Dias seguidos de falta',
];

/**
 * Célula de taxa: percentual (a partir de $minAlunos) e "k de n" embaixo.
 *
 * @param array{k: int, n: int, pct: float|null} $taxa
 */
$celulaTaxa = static function (array $taxa, string $vazio = '—') use ($e, $num, $minAlunos): string {
    $n = (int)$taxa['n'];
    if ($n === 0) {
        return '<span class="text-secondary">' . $e($vazio) . '</span>';
    }
    $base = $num((int)$taxa['k']) . ' de ' . $num($n);
    if ($taxa['pct'] === null) {
        return '<span class="text-secondary" title="Menos de ' . $minAlunos . ' alunos: o percentual varia muito por acaso">'
            . 'poucos</span><div class="small text-secondary">' . $base . '</div>';
    }

    return '<span class="fw-semibold">' . number_format((float)$taxa['pct'], 0, ',', '.') . '%</span>'
        . '<div class="small text-secondary">' . $base . '</div>';
};
$celulaDias = static function (?float $mediana, int $n) use ($e, $num): string {
    if ($mediana === null) {
        return '<span class="text-secondary">—</span>';
    }
    $dias = (int)round($mediana);

    return '<span class="fw-semibold">' . $num($dias) . ' ' . ($dias === 1 ? 'dia' : 'dias') . '</span>'
        . '<div class="small text-secondary">mediana de ' . $num($n) . '</div>';
};
$celulaPorCem = static function (array $linha) use ($num, $porCem): string {
    if ((int)$linha['alunos'] === 0) {
        return '<span class="fw-semibold">' . $num((int)$linha['em_risco']) . '</span>'
            . '<div class="small text-secondary">alunos</div>';
    }

    return '<span class="fw-semibold">' . $porCem($linha['por_100']) . '</span>'
        . '<div class="small text-secondary">' . $num((int)$linha['em_risco']) . ' de ' . $num((int)$linha['alunos']) . '</div>';
};
$total = is_array($porCurso) ? $porCurso['total'] : null;
$repFaltaPendente = is_array($total) && (int)$total['rep_falta']['n'] === 0;
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
    <div class="flex-grow-1" style="flex-basis: 0; min-width: 280px;">
        <h1 class="h4 mb-1">Resultados dos alunos em risco</h1>
        <p class="mb-1">
            <span class="badge text-bg-secondary fw-normal">Visível só para administradores</span>
        </p>
        <p class="text-secondary mb-0">
            Por curso: o que a equipe fez com os alunos em alarme crítico, se eles voltaram a frequentar e se mantiveram,
            e como terminaram o semestre.
            <?php if (is_array($execucao)): ?>
                <br><?= $e((string)($execucao['periodo'] ?: 'Semestre atual')) ?>
                · desde <?= $e($dataLonga($execucao['data_inicio'] ?? '')) ?>
                · dados até <?= $e($dataLonga($execucao['data_corte'] ?? '')) ?>
                · análise gerada em <?= $e(date('d/m/Y H:i', strtotime((string)$execucao['executado_em']) ?: time())) ?>
            <?php endif; ?>
        </p>
    </div>
    <form method="post" action="<?= $e(url('/resultados/gerar')) ?>" class="text-md-end">
        <button type="submit" class="btn btn-outline-primary">Gerar análise</button>
        <p class="small text-secondary mb-0 mt-1" style="max-width: 260px;">
            Recalcula com os contatos, os alarmes e as faltas da última coleta (a mesma análise da tela de eficácia).
        </p>
    </form>
</div>

<?php if (!empty($sucesso)): ?>
    <div class="alert alert-success"><?= $e((string)$sucesso) ?></div>
<?php endif; ?>
<?php if (!empty($erro)): ?>
    <div class="alert alert-danger"><?= $e((string)$erro) ?></div>
<?php endif; ?>

<?php if (is_array($total)): ?>
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="text-secondary small">Alunos com alarme crítico</div>
                <div class="fs-3 fw-semibold"><?= $num((int)$total['em_risco']) ?></div>
                <div class="small text-secondary">
                    <?php if ($total['por_100'] !== null): ?>
                        <?= $porCem($total['por_100']) ?> a cada 100 alunos (<?= $num((int)$total['alunos']) ?> no semestre)
                    <?php else: ?>
                        no semestre
                    <?php endif; ?>
                </div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="text-secondary small">Receberam contato da equipe</div>
                <div class="fs-3 fw-semibold"><?= $num((int)$total['contato_equipe']['k']) ?></div>
                <div class="small text-secondary">
                    <?php if ($total['contato_equipe']['pct'] !== null): ?>
                        <?= number_format((float)$total['contato_equipe']['pct'], 0, ',', '.') ?>% dos alunos com alarme crítico
                    <?php else: ?>
                        dos alunos com alarme crítico
                    <?php endif; ?>
                    <?php if ($total['dias_mediana'] !== null): ?>
                        · mediana de <?= $num((int)round($total['dias_mediana'])) ?> dias do alarme ao contato
                    <?php endif; ?>
                </div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="text-secondary small">Voltaram e se mantiveram</div>
                <div class="fs-3 fw-semibold">
                    <?= $total['voltou_manteve']['pct'] !== null
                        ? number_format((float)$total['voltou_manteve']['pct'], 0, ',', '.') . '%'
                        : '—' ?>
                </div>
                <div class="small text-secondary">
                    <?= $num((int)$total['voltou_manteve']['k']) ?> de <?= $num((int)$total['voltou_manteve']['n']) ?> com as 4 semanas medidas
                    <?php if ((int)$total['aguardando'] > 0): ?>
                        · <?= $num((int)$total['aguardando']) ?> aguardando
                    <?php endif; ?>
                </div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="text-secondary small">Reprovaram por falta</div>
                <?php if ($repFaltaPendente): ?>
                    <div class="fs-5 fw-semibold text-secondary mt-1">No fim do semestre</div>
                    <div class="small text-secondary">Preenchido quando o semestre fecha (referência histórica).</div>
                <?php else: ?>
                    <div class="fs-3 fw-semibold">
                        <?= $total['rep_falta']['pct'] !== null
                            ? number_format((float)$total['rep_falta']['pct'], 0, ',', '.') . '%'
                            : '—' ?>
                    </div>
                    <div class="small text-secondary">
                        <?= $num((int)$total['rep_falta']['k']) ?> de <?= $num((int)$total['rep_falta']['n']) ?> alunos com alarme crítico
                    </div>
                <?php endif; ?>
            </div></div>
        </div>
    </div>

    <section class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h6 fw-bold mb-1">Por curso</h2>
            <p class="small text-secondary mb-3">
                Todos os números são por aluno no curso. Percentual só com <?= $minAlunos ?> alunos ou mais na base;
                abaixo disso, só a contagem. Clique no curso para ver as disciplinas.
            </p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small tabela-resultados">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Curso</th>
                            <th scope="col" class="text-end">Alarme crítico<br><span class="fw-normal">por 100 alunos</span></th>
                            <th scope="col" class="text-end">Contato<br><span class="fw-normal">da equipe</span></th>
                            <th scope="col" class="text-end">Dias até o<br><span class="fw-normal">1º contato</span></th>
                            <th scope="col" class="text-end">Voltou e<br><span class="fw-normal">manteve</span></th>
                            <th scope="col" class="text-end">Recaída</th>
                            <th scope="col" class="text-end">Reprovou<br><span class="fw-normal">por falta</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($porCurso['cursos'] as $linha): ?>
                            <?php $selecionado = is_array($curso) && (int)$curso['id'] === (int)$linha['curso_id']; ?>
                            <tr class="<?= $selecionado ? 'table-active' : '' ?>">
                                <th scope="row" class="fw-normal">
                                    <a href="<?= $e(url('/resultados') . '?curso=' . (int)$linha['curso_id'] . '#disciplinas') ?>">
                                        <?= $e((string)$linha['nome_curso']) ?>
                                    </a>
                                </th>
                                <td class="text-end"><?= $celulaPorCem($linha) ?></td>
                                <td class="text-end"><?= $celulaTaxa($linha['contato_equipe']) ?></td>
                                <td class="text-end"><?= $celulaDias($linha['dias_mediana'], (int)$linha['dias_n']) ?></td>
                                <td class="text-end"><?= $celulaTaxa($linha['voltou_manteve']) ?></td>
                                <td class="text-end"><?= $celulaTaxa($linha['recaida']) ?></td>
                                <td class="text-end"><?= $celulaTaxa($linha['rep_falta'], 'fim do semestre') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-semibold border-top">
                            <th scope="row">Todos os cursos</th>
                            <td class="text-end"><?= $celulaPorCem($total) ?></td>
                            <td class="text-end"><?= $celulaTaxa($total['contato_equipe']) ?></td>
                            <td class="text-end"><?= $celulaDias($total['dias_mediana'], (int)$total['dias_n']) ?></td>
                            <td class="text-end"><?= $celulaTaxa($total['voltou_manteve']) ?></td>
                            <td class="text-end"><?= $celulaTaxa($total['recaida']) ?></td>
                            <td class="text-end"><?= $celulaTaxa($total['rep_falta'], 'fim do semestre') ?></td>
                        </tr>
                        <?php if (is_array($referencia)): ?>
                            <tr class="text-secondary">
                                <th scope="row" class="fw-normal">
                                    Antes do MAPA
                                    <div class="small"><?= $e(implode(' e ', $referencia['periodos'])) ?>, risco recalculado sobre as faltas reais</div>
                                </th>
                                <td class="text-end"><?= $celulaPorCem($referencia) ?></td>
                                <td class="text-end">—</td>
                                <td class="text-end">—</td>
                                <td class="text-end"><?= $celulaTaxa($referencia['voltou_manteve'], 'recalcular') ?></td>
                                <td class="text-end"><?= $celulaTaxa($referencia['recaida'], 'recalcular') ?></td>
                                <td class="text-end"><?= $celulaTaxa($referencia['rep_falta']) ?></td>
                            </tr>
                        <?php endif; ?>
                    </tfoot>
                </table>
            </div>
        </div>
    </section>

    <?php if (is_array($curso)): ?>
        <section class="card border-0 shadow-sm mb-4" id="disciplinas">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
                    <h2 class="h6 fw-bold mb-0">Disciplinas de <?= $e((string)$curso['nome_curso']) ?></h2>
                    <a class="small" href="<?= $e(url('/resultados')) ?>">Ver todos os cursos</a>
                </div>
                <p class="small text-secondary mb-3">
                    Alunos com alarme crítico na disciplina e a presença só nela, nas 2 semanas depois do alarme e nas
                    2 seguintes (mínimo de 2 dias de aula por janela). O contato da equipe é com o aluno, em qualquer
                    disciplina. Reprovação por falta não é registrada por disciplina. Disciplinas com mais alunos em risco
                    primeiro.
                </p>
                <?php if ($disciplinas === []): ?>
                    <p class="text-secondary mb-0">Nenhuma disciplina deste curso na análise.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Disciplina</th>
                                    <th scope="col" class="text-end">Alarme crítico<br><span class="fw-normal">por 100 alunos</span></th>
                                    <th scope="col" class="text-end">Contato<br><span class="fw-normal">da equipe</span></th>
                                    <th scope="col" class="text-end">Dias até o<br><span class="fw-normal">1º contato</span></th>
                                    <th scope="col" class="text-end">Voltou e<br><span class="fw-normal">manteve</span></th>
                                    <th scope="col" class="text-end">Recaída</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($disciplinas as $linha): ?>
                                    <tr>
                                        <th scope="row" class="fw-normal">
                                            <?= $e((string)$linha['disciplina']) ?>
                                            <div class="small text-secondary">
                                                <code><?= $e((string)$linha['codigo_disciplina']) ?></code>
                                                <?php $semestreOferta = View::rotuloSemestre($linha['semestre_oferta']); ?>
                                                <?php if ($semestreOferta !== ''): ?>
                                                    · <?= $e($semestreOferta) ?> semestre
                                                <?php endif; ?>
                                            </div>
                                        </th>
                                        <td class="text-end"><?= $celulaPorCem($linha) ?></td>
                                        <td class="text-end"><?= $celulaTaxa($linha['contato_equipe']) ?></td>
                                        <td class="text-end"><?= $celulaDias($linha['dias_mediana'], (int)$linha['dias_n']) ?></td>
                                        <td class="text-end"><?= $celulaTaxa($linha['voltou_manteve']) ?></td>
                                        <td class="text-end"><?= $celulaTaxa($linha['recaida']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if (is_array($alarmes)): ?>
        <?php $faixas = Repo::FAIXAS_ACOES; ?>
        <section class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h6 fw-bold mb-1">
                    Alarmes: resolução e ações<?= is_array($curso) ? ' em ' . $e((string)$curso['nome_curso']) : '' ?>
                </h2>
                <p class="small text-secondary mb-3">
                    Informação de apoio, contada por alarme (episódio). Resolvido = ficou 14 dias ou mais sem aparecer, com aulas
                    lançadas nesse período. O número de ações cresce com a duração do alarme (o e-mail automático é reenviado
                    a cada 14 dias) e não mede o efeito da ação; muito alarme some sem nenhuma ação.
                </p>
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Tipo de alarme</th>
                                <th scope="col" class="text-end">Episódios</th>
                                <th scope="col" class="text-end">Ativos</th>
                                <th scope="col" class="text-end">Em observação</th>
                                <th scope="col" class="text-end">Resolvidos</th>
                                <th scope="col" class="text-end">Recaíram</th>
                                <th scope="col" class="text-end">Outros</th>
                                <th scope="col" class="text-end">Dias até resolver</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($alarmes['tipos'] + ['total' => $alarmes['total']] as $tipo => $grupo): ?>
                                <tr class="<?= $tipo === 'total' ? 'fw-semibold border-top' : '' ?>">
                                    <th scope="row" class="<?= $tipo === 'total' ? '' : 'fw-normal' ?>">
                                        <?= $e($tipo === 'total' ? 'Todos' : ($rotulosTipo[$tipo] ?? $tipo)) ?>
                                    </th>
                                    <td class="text-end"><?= $num((int)$grupo['episodios']) ?></td>
                                    <td class="text-end"><?= $num((int)$grupo['ativos']) ?></td>
                                    <td class="text-end"><?= $num((int)$grupo['observacao']) ?></td>
                                    <td class="text-end"><?= $num((int)$grupo['resolvidos']) ?></td>
                                    <td class="text-end"><?= $celulaTaxa($grupo['recaida']) ?></td>
                                    <td class="text-end" title="Trancou, saiu, regra alterada ou fim do semestre">
                                        <?= $num((int)$grupo['outros']) ?>
                                    </td>
                                    <td class="text-end"><?= $celulaDias($grupo['dias_mediana'], (int)$grupo['resolvidos']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php $acoesTotal = $alarmes['total']['acoes']; ?>
                <h3 class="h6 fw-semibold mb-2">Ações até resolver (alarmes resolvidos)</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Ações no episódio</th>
                                <?php foreach ($faixas as $faixa): ?>
                                    <th scope="col" class="text-end"><?= $faixa === max($faixas) ? $faixa . ' ou mais' : (string)$faixa ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <th scope="row" class="fw-normal">Só automáticas (ou nenhuma)</th>
                                <?php foreach ($faixas as $faixa): ?>
                                    <td class="text-end"><?= $num((int)$acoesTotal[$faixa]['so_automaticas']) ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <tr>
                                <th scope="row" class="fw-normal">Com ação da equipe</th>
                                <?php foreach ($faixas as $faixa): ?>
                                    <td class="text-end"><?= $num((int)$acoesTotal[$faixa]['com_equipe']) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4">
        <div class="card-body small">
            <h2 class="h6 fw-bold">Como ler</h2>
            <ul class="mb-0 ps-3 d-flex flex-column gap-1">
                <li><strong>Quem entra:</strong> alunos com alarme crítico no semestre (os mesmos da tela Alarmes), contados
                    uma vez por curso, mesmo com vários alarmes.</li>
                <li><strong>Alarme crítico por 100 alunos:</strong> onde o problema se concentra. É a coluna para decidir onde agir.</li>
                <li><strong>Contato da equipe:</strong> ligação, WhatsApp, conversa, e-mail (pelo botão ou registrado),
                    assistência. O e-mail automático não conta. Dias = do alarme crítico ao 1º contato da equipe no dia dele ou depois.</li>
                <li><strong>Voltou e manteve:</strong> 75% de presença ou mais nas 2 semanas depois do alarme crítico e nas
                    2 seguintes. Só entra quem já tem as 4 semanas nos dados (os demais estão "aguardando").
                    <strong>Recaída:</strong> entre os que voltaram, os que ficaram abaixo de 75% nas semanas 3 e 4.</li>
                <li><strong>Reprovou por falta:</strong> preenchido no fechamento do semestre.</li>
                <li><strong>Antes do MAPA:</strong> semestres anteriores ao MAPA, com dados reais (faltas dia a dia, situação
                    final). Como não havia alarme gravado, quem estava em risco é recalculado aplicando as regras (valores
                    padrão) sobre as faltas reais. Serve de referência, não de prova: outras mudanças entre os semestres
                    também mexem nesses números.</li>
                <li>Diferença entre cursos ou disciplinas não prova que a ação funcionou: o perfil dos alunos muda de um curso
                    para outro, e com poucos alunos a taxa varia muito por acaso.</li>
            </ul>
        </div>
    </section>
<?php endif; ?>
