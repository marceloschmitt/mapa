<?php

$linhas = $linhas ?? [];
$disciplinasPorLinha = $disciplinasPorLinha ?? [];
$totalAlunos = (int)($totalAlunos ?? 0);
$semSeletorCurso = !empty($semSeletorCurso);
$cursoSelecionado = (string)($cursoSelecionado ?? 'todos');
$cursosDisponiveis = $cursosDisponiveis ?? [];
$filtroNome = (string)($filtroNome ?? '');
$filtroAtestado = (string)($filtroAtestado ?? 'todos');
$meta = $meta ?? null;
$periodosDisponiveis = $periodosDisponiveis ?? [];
$semestreSelecionado = (string)($semestreSelecionado ?? '');
$atestadosPorLinha = $atestadosPorLinha ?? [];
$linkConferenciaBase = (string)($linkConferenciaBase ?? url('/passe-livre/conferencia'));
$mostrarBadgeCurso = $semSeletorCurso;
$podeGerarPasseLivre = !empty($podeGerarPasseLivre);
$podeAssinarPasseLivre = !empty($podeAssinarPasseLivre);

$brasaoUrl = asset('assets/img/brasao.jpeg');

/**
 * @param mixed $valor
 */
$fmtPct = static function ($valor): string {
    if ($valor === null || $valor === '' || !is_numeric($valor)) {
        return '—';
    }

    return number_format((float)$valor, 1, ',', '.') . '%';
};

$dataExtenso = static function (): string {
    $meses = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril',
        5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto',
        9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];
    $mes = $meses[(int)date('n')] ?? '';

    return sprintf('Porto Alegre-RS, %d de %s de %d', (int)date('j'), $mes, (int)date('Y'));
};
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div class="flex-grow-1" style="flex-basis: 0; min-width: 280px;">
        <h1 class="h4 mb-1">Passe livre</h1>
        <?php if ($mostrarBadgeCurso): ?>
            <p class="mb-1">
                <span class="badge text-bg-primary text-wrap text-start fw-normal" style="font-size: 0.85rem;">
                    <?= htmlspecialchars($cursoExibido ?? 'Todos os cursos', ENT_QUOTES, 'UTF-8') ?>
                </span>
            </p>
        <?php endif; ?>
        <p class="text-secondary mb-2">
            <?php if (is_array($meta)): ?>
                Frequência dos alunos ativos e formandos em
                <?= htmlspecialchars((string)$meta['periodo'], ENT_QUOTES, 'UTF-8') ?>
                (<?= htmlspecialchars((string)$meta['data_inicial'], ENT_QUOTES, 'UTF-8') ?>
                a <?= htmlspecialchars((string)$meta['data_final'], ENT_QUOTES, 'UTF-8') ?>).
                Clique na linha para ver as disciplinas.
            <?php else: ?>
                Frequência dos alunos ativos e formandos nos três semestres anteriores.
                Selecione o semestre quando houver dados gerados.
            <?php endif; ?>
        </p>
        <?php if (is_array($meta)): ?>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge text-bg-secondary">
                    <?= $totalAlunos ?> registro<?= $totalAlunos === 1 ? '' : 's' ?>
                </span>
                <span class="badge text-bg-light text-dark border">
                    Gerado em <?= htmlspecialchars((string)($meta['gerado_em'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($podeGerarPasseLivre): ?>
        <div class="text-md-end">
            <form method="post" action="<?= htmlspecialchars(url('/passe-livre/gerar'), ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="btn btn-primary">Gerar passe livre</button>
            </form>
            <p class="small text-secondary mb-0 mt-1" style="max-width: 280px;">
                Gera os 3 semestres anteriores ao atual. Execute no início do semestre, uma vez.
            </p>
        </div>
    <?php endif; ?>
    <?php if ($periodosDisponiveis !== []): ?>
        <div class="w-100">
            <form id="form-passe-livre-filtro" method="get"
                  action="<?= htmlspecialchars(url('/passe-livre'), ENT_QUOTES, 'UTF-8') ?>"
                  class="d-flex flex-wrap align-items-end gap-2">
                <div>
                    <label for="semestre" class="form-label mb-0 small text-secondary">Semestre</label>
                    <select class="form-select" id="semestre" name="semestre" style="min-width: 120px;"
                            onchange="this.form.submit()">
                        <?php foreach ($periodosDisponiveis as $periodo): ?>
                            <option value="<?= htmlspecialchars((string)$periodo, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $semestreSelecionado === (string)$periodo ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$periodo, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filtro-nome" class="form-label mb-0 small text-secondary">Nome</label>
                    <input type="search" class="form-control" id="filtro-nome" name="nome"
                           value="<?= htmlspecialchars($filtroNome, ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Filtrar por nome" style="min-width: 200px;"
                           autocomplete="off">
                </div>
                <?php if (!$semSeletorCurso && $cursosDisponiveis !== []): ?>
                    <div>
                        <label for="curso" class="form-label mb-0 small text-secondary">Curso</label>
                        <select class="form-select" id="curso" name="curso" style="min-width: 260px;"
                                onchange="this.form.submit()">
                            <option value="todos" <?= $cursoSelecionado === 'todos' ? 'selected' : '' ?>>
                                <?= htmlspecialchars($rotuloGeral ?? 'Todos os cursos', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php foreach ($cursosDisponiveis as $curso): ?>
                                <option value="<?= (int)$curso['id'] ?>"
                                    <?= $cursoSelecionado === (string)$curso['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string)$curso['nome_curso'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div>
                    <label for="atestado" class="form-label mb-0 small text-secondary">Atestado</label>
                    <select class="form-select" id="atestado" name="atestado" style="min-width: 150px;"
                            onchange="this.form.submit()">
                        <option value="todos" <?= $filtroAtestado === 'todos' ? 'selected' : '' ?>>Todos</option>
                        <option value="emitidos" <?= $filtroAtestado === 'emitidos' ? 'selected' : '' ?>>Emitidos</option>
                        <option value="nao_emitidos" <?= $filtroAtestado === 'nao_emitidos' ? 'selected' : '' ?>>Não emitidos</option>
                    </select>
                </div>
                <?php
                $temFiltroExtra = $filtroNome !== ''
                    || $filtroAtestado !== 'todos'
                    || (!$semSeletorCurso && $cursoSelecionado !== 'todos');
                if ($temFiltroExtra):
                    $urlLimpar = url('/passe-livre');
                    if ($semestreSelecionado !== '') {
                        $urlLimpar .= '?semestre=' . rawurlencode($semestreSelecionado);
                    }
                ?>
                    <a href="<?= htmlspecialchars($urlLimpar, ENT_QUOTES, 'UTF-8') ?>"
                       class="btn btn-outline-secondary">Limpar</a>
                <?php endif; ?>
            </form>
            <script>
            (function () {
                const form = document.getElementById('form-passe-livre-filtro');
                const nome = document.getElementById('filtro-nome');
                if (!form || !nome) {
                    return;
                }
                let timer = null;
                nome.addEventListener('input', function () {
                    clearTimeout(timer);
                    timer = setTimeout(function () {
                        form.submit();
                    }, 400);
                });
            })();
            </script>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($sucesso)): ?>
    <div class="alert alert-success"><?= htmlspecialchars($sucesso, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<?php if (!empty($erro)): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<?php if (!empty($avisoCoordenador)): ?>
    <div class="alert alert-warning"><?= htmlspecialchars($avisoCoordenador, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<?php if (is_array($meta) && empty($erro) && empty($avisoCoordenador) && $linhas === []): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-secondary">
            <?php if ($filtroNome !== ''): ?>
                Nenhum aluno encontrado para “<?= htmlspecialchars($filtroNome, ENT_QUOTES, 'UTF-8') ?>”.
            <?php elseif ($filtroAtestado === 'emitidos'): ?>
                Nenhum atestado emitido com os filtros selecionados.
            <?php elseif ($filtroAtestado === 'nao_emitidos'): ?>
                Todos os alunos com os filtros selecionados já têm atestado emitido.
            <?php else: ?>
                Nenhum aluno com frequência neste semestre.
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($linhas !== []): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small tabela-passe-livre">
                    <thead class="table-light">
                        <tr>
                            <th class="text-end pe-1" style="width: 2.5rem;">#</th>
                            <th>Nome</th>
                            <th>Matrícula</th>
                            <th>Curso</th>
                            <th class="text-end">Frequência*</th>
                        </tr>
                    </thead>
                    <tbody id="corpoPasseLivre">
                        <?php $dadosLinhas = []; ?>
                        <?php foreach ($linhas as $i => $linha): ?>
                            <?php
                            $nomeSocial = trim((string)($linha['nome_social'] ?? ''));
                            $nome = $nomeSocial !== ''
                                ? $nomeSocial
                                : trim((string)($linha['nome'] ?? ''));
                            $disciplinas = $disciplinasPorLinha[(int)$linha['id']] ?? [];
                            $atestado = $atestadosPorLinha[(int)$linha['id']] ?? null;
                            $payload = [
                                'id' => (int)$linha['id'],
                                'nome' => $nome,
                                'matricula' => (string)($linha['matricula'] ?? ''),
                                'curso' => (string)($linha['nome_curso'] ?? ''),
                                'periodo' => (string)($linha['periodo'] ?? ($meta['periodo'] ?? '')),
                                'ingresso' => (string)($linha['ano_semestre_ingresso'] ?? ''),
                                'frequencia' => $linha['frequencia'],
                                'disciplinas' => array_map(
                                    static function (array $d): array {
                                        return array_filter([
                                            'codigo' => (string)($d['codigo_disciplina'] ?? ''),
                                            'nome' => (string)($d['disciplina'] ?? ''),
                                            'frequencia' => $d['frequencia'],
                                            'situacao' => (string)($d['situacao'] ?? ''),
                                            'data_trancamento' => (string)($d['data_trancamento'] ?? ''),
                                        ], static fn($v): bool => $v !== '' && $v !== null);
                                    },
                                    $disciplinas
                                ),
                                'atestado' => null,
                            ];
                            if (is_array($atestado)) {
                                $codigo = (string)$atestado['codigo_verificacao'];
                                $sep = str_contains($linkConferenciaBase, '?') ? '&' : '?';
                                $payload['atestado'] = [
                                    'numero' => (int)$atestado['numero'],
                                    'ano' => (int)$atestado['ano'],
                                    'numero_formatado' => (string)$atestado['numero_formatado'],
                                    'data_documento' => (string)$atestado['data_documento'],
                                    'assinado_em' => (string)$atestado['assinado_em'],
                                    'assinante_nome' => (string)($atestado['assinante_nome'] ?? ''),
                                    'assinante_cargo' => (string)($atestado['assinante_cargo'] ?? ''),
                                    'assinante_portaria' => (string)($atestado['assinante_portaria'] ?? ''),
                                    'assinado_em_fmt' => \Mapa\Lib\PasseLivreAtestadoPdf::formatarAssinadoEm(
                                        (string)$atestado['assinado_em']
                                    ),
                                    'codigo_verificacao' => $codigo,
                                    'link_conferencia' => $linkConferenciaBase . $sep . 'c=' . rawurlencode($codigo),
                                ];
                            }
                            $numerosAnteriores = is_array($atestado)
                                ? array_column($atestado['anteriores'] ?? [], 'numero_formatado')
                                : [];
                            $dadosLinhas[(int)$linha['id']] = $payload;
                            ?>
                            <tr class="linha-passe-livre<?= is_array($atestado) ? ' is-assinado' : '' ?>"
                                tabindex="0"
                                role="button"
                                data-id="<?= (int)$linha['id'] ?>"
                                <?php if (is_array($atestado)): ?>title="Assinado"<?php endif; ?>>
                                <td class="text-end text-secondary pe-1"><?= $i + 1 ?></td>
                                <td class="fw-semibold">
                                    <?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>
                                    <span class="badge text-bg-success fw-normal ms-1 numero-atestado-linha"<?= is_array($atestado) ? '' : ' hidden' ?>>
                                        <?= is_array($atestado) ? 'Nº ' . htmlspecialchars((string)$atestado['numero_formatado'], ENT_QUOTES, 'UTF-8') : '' ?>
                                    </span>
                                    <span class="badge text-bg-light border text-secondary fw-normal ms-1 numeros-anteriores-linha"
                                          data-numeros="<?= htmlspecialchars(implode(',', $numerosAnteriores), ENT_QUOTES, 'UTF-8') ?>"
                                          title="Números anteriores deste aluno no semestre, ainda válidos na conferência"<?= $numerosAnteriores === [] ? ' hidden' : '' ?>>
                                        <?= (count($numerosAnteriores) > 1 ? 'anteriores: Nº ' : 'anterior: Nº ')
                                            . htmlspecialchars(implode(', ', $numerosAnteriores), ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars((string)($linha['matricula'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string)($linha['nome_curso'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="text-end">
                                    <code><?= htmlspecialchars($fmtPct($linha['frequencia'] ?? null), ENT_QUOTES, 'UTF-8') ?></code>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-secondary px-3 py-2 mb-0 border-top">
                * A frequência é o percentual de presença em relação ao número de aulas ministradas.
            </p>
        </div>
    </div>

    <script type="application/json" id="dadosPasseLivre"><?= json_encode(
        (object)$dadosLinhas,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
    ) ?></script>

    <div class="modal fade" id="modalPasseLivre" tabindex="-1"
         aria-labelledby="modalPasseLivreTitulo" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content border-0 shadow">
                <div class="modal-header py-2 px-3 bg-primary text-white">
                    <h2 class="modal-title h6 mb-0" id="modalPasseLivreTitulo">Visualizar Documento</h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Fechar"></button>
                </div>
                <div class="modal-body p-3 p-md-4 bg-light">
                    <div class="atestado-passe-livre mx-auto bg-white border shadow-sm p-4 p-md-5">
                        <div class="atestado-cabecalho text-center mb-3">
                            <img src="<?= htmlspecialchars($brasaoUrl, ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Brasão da República Federativa do Brasil"
                                 class="atestado-brasao-img">
                            <div class="atestado-cabecalho-texto small fw-bold text-uppercase">
                                <div>Ministério da Educação</div>
                                <div>Secretaria de Educação Profissional e Tecnológica</div>
                                <div>Instituto Federal de Educação, Ciência e Tecnologia do Rio Grande do Sul</div>
                            </div>
                        </div>

                        <p class="atestado-titulo fw-bold text-uppercase mb-2">
                            Atestado de Frequência Nº
                            <span id="modalPasseLivreNumero" class="atestado-numero-vazio"></span>
                            /
                            <span id="modalPasseLivreAno" class="atestado-numero-vazio"></span>
                        </p>

                        <div class="small mb-4 text-end" id="modalPasseLivreData"><?= htmlspecialchars($dataExtenso(), ENT_QUOTES, 'UTF-8') ?></div>

                        <p class="small text-justify mb-4" id="modalPasseLivreTexto"></p>

                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered align-middle mb-0 small atestado-tabela">
                                <thead class="table-light">
                                    <tr>
                                        <th>Semestre</th>
                                        <th>Código</th>
                                        <th>Disciplina</th>
                                        <th class="text-end">Frequência*</th>
                                    </tr>
                                </thead>
                                <tbody id="modalPasseLivreDisciplinas"></tbody>
                            </table>
                        </div>

                        <p class="small text-secondary mb-3">
                            * A frequência é o percentual de presença em relação ao número de aulas ministradas.
                        </p>

                        <p class="small text-justify mt-3 mb-0 d-none" id="modalPasseLivreConferencia"></p>

                        <div class="atestado-assinatura text-center small">
                            <p class="fst-italic mb-2" id="modalPasseLivreAssinaturaData"></p>
                            <div id="modalPasseLivreAssinante" class="d-none">
                                <p class="fw-bold mb-1" id="modalPasseLivreAssinanteNome"></p>
                                <p class="mb-1" id="modalPasseLivreAssinanteCargo"></p>
                                <p class="mb-0" id="modalPasseLivreAssinantePortaria"></p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer justify-content-between gap-2 flex-wrap">
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if ($podeAssinarPasseLivre): ?>
                            <button type="button" class="btn btn-primary" id="modalPasseLivreAssinar">
                                Assinar
                            </button>
                        <?php endif; ?>
                        <a href="#" class="btn btn-success d-none" id="modalPasseLivrePdf" download>
                            Baixar PDF
                        </a>
                    </div>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
                </div>
            </div>
        </div>
    </div>

    <style>
        .tabela-passe-livre .linha-passe-livre { cursor: pointer; }
        .tabela-passe-livre .linha-passe-livre:focus {
            outline: 2px solid #2c5282;
            outline-offset: -2px;
        }
        .tabela-passe-livre .linha-passe-livre.is-assinado > * {
            background-color: #e8f6ee;
        }
        .tabela-passe-livre .linha-passe-livre.is-assinado > :first-child {
            box-shadow: inset 4px 0 0 #198754;
        }
        .atestado-passe-livre {
            max-width: 820px;
            font-family: Georgia, "Times New Roman", Times, serif;
            color: #111;
            line-height: 1.45;
        }
        .atestado-brasao-img {
            display: block;
            width: min(180px, 39%);
            max-width: 100%;
            height: auto;
            margin: 0 auto 0.15rem;
            object-fit: contain;
        }
        .atestado-cabecalho-texto {
            line-height: 1.2;
        }
        .atestado-cabecalho-texto > div + div {
            margin-top: 0.1rem;
        }
        .atestado-titulo {
            font-size: 0.8rem;
            margin-bottom: 0.5rem;
        }
        .atestado-numero-vazio {
            display: inline-block;
            min-width: 4.5rem;
            border-bottom: 1px solid #333;
            vertical-align: baseline;
            margin: 0 0.15rem;
        }
        .atestado-numero-vazio.preenchido {
            border-bottom: none;
            min-width: 0;
            font-weight: 700;
        }
        .atestado-tabela th,
        .atestado-tabela td {
            vertical-align: middle;
        }
        .text-justify {
            text-align: justify;
        }
        .atestado-assinatura {
            margin-top: 3.5rem;
            padding-top: 1rem;
        }
        .atestado-assinatura p {
            margin-bottom: 0.25rem;
        }
    </style>
    <script>
    window.addEventListener('load', function () {
        const modalEl = document.getElementById('modalPasseLivre');
        if (!modalEl || typeof bootstrap === 'undefined') {
            return;
        }

        const texto = document.getElementById('modalPasseLivreTexto');
        const assinaturaData = document.getElementById('modalPasseLivreAssinaturaData');
        const assinanteBloco = document.getElementById('modalPasseLivreAssinante');
        const assinanteNome = document.getElementById('modalPasseLivreAssinanteNome');
        const assinanteCargo = document.getElementById('modalPasseLivreAssinanteCargo');
        const assinantePortaria = document.getElementById('modalPasseLivreAssinantePortaria');
        const tbody = document.getElementById('modalPasseLivreDisciplinas');
        const pdfLink = document.getElementById('modalPasseLivrePdf');
        const btnAssinar = document.getElementById('modalPasseLivreAssinar');
        const podeAssinar = <?= $podeAssinarPasseLivre ? 'true' : 'false' ?>;
        const elNumero = document.getElementById('modalPasseLivreNumero');
        const elAno = document.getElementById('modalPasseLivreAno');
        const elData = document.getElementById('modalPasseLivreData');
        const elConferencia = document.getElementById('modalPasseLivreConferencia');
        const pdfBase = <?= json_encode(url('/passe-livre/pdf'), JSON_UNESCAPED_UNICODE) ?>;
        const assinarUrl = <?= json_encode(url('/passe-livre/assinar'), JSON_UNESCAPED_UNICODE) ?>;
        const dataHoje = <?= json_encode($dataExtenso(), JSON_UNESCAPED_UNICODE) ?>;
        const dadosPorId = JSON.parse(document.getElementById('dadosPasseLivre').textContent || '{}');
        let dadosAtuais = null;

        function fmtPct(valor) {
            if (valor === null || valor === undefined || valor === '' || Number.isNaN(Number(valor))) {
                return '—';
            }
            return Number(valor).toLocaleString('pt-BR', {
                minimumFractionDigits: 1,
                maximumFractionDigits: 1
            }) + '%';
        }

        function fmtFreqDiscHtml(d) {
            const sit = String((d && d.situacao) || '').trim();
            if (sit !== '') {
                const data = String((d && d.data_trancamento) || '').trim();
                if (data !== '') {
                    return escapeHtml(sit) + '<br>' + escapeHtml(data);
                }
                return escapeHtml(sit);
            }
            return escapeHtml(fmtPct(d && d.frequencia));
        }

        function escapeHtml(texto) {
            return String(texto)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function valorOu(traco, valor) {
            const limpo = String(valor || '').trim();
            return limpo !== '' ? limpo : traco;
        }

        function limparNumero() {
            elNumero.textContent = '';
            elAno.textContent = '';
            elNumero.classList.add('atestado-numero-vazio');
            elAno.classList.add('atestado-numero-vazio');
            elNumero.classList.remove('preenchido');
            elAno.classList.remove('preenchido');
            elData.textContent = dataHoje;
            elConferencia.classList.add('d-none');
            elConferencia.textContent = '';
            assinaturaData.textContent = '';
            if (assinanteBloco) {
                assinanteBloco.classList.add('d-none');
            }
            if (assinanteNome) {
                assinanteNome.textContent = '';
            }
            if (assinanteCargo) {
                assinanteCargo.textContent = '';
            }
            if (assinantePortaria) {
                assinantePortaria.textContent = '';
            }
            pdfLink.classList.add('d-none');
            pdfLink.href = '#';
            if (btnAssinar) {
                btnAssinar.classList.remove('d-none');
                btnAssinar.disabled = false;
                btnAssinar.textContent = 'Assinar';
                btnAssinar.dataset.renovar = '0';
            }
        }

        function aplicarAtestado(atestado) {
            if (!atestado) {
                limparNumero();
                return;
            }

            elNumero.textContent = String(atestado.numero);
            elAno.textContent = String(atestado.ano);
            elNumero.classList.add('preenchido');
            elAno.classList.add('preenchido');
            elData.textContent = atestado.data_documento || dataHoje;
            assinaturaData.textContent = '(Assinado digitalmente em '
                + (atestado.assinado_em_fmt || atestado.assinado_em || '')
                + ')';

            const nomeAss = String(atestado.assinante_nome || '').trim();
            const cargoAss = String(atestado.assinante_cargo || '').trim();
            const portariaAss = String(atestado.assinante_portaria || '').trim();
            if (assinanteBloco && (nomeAss || cargoAss || portariaAss)) {
                if (assinanteNome) {
                    assinanteNome.textContent = nomeAss.toLocaleUpperCase('pt-BR');
                }
                if (assinanteCargo) {
                    assinanteCargo.textContent = cargoAss;
                    assinanteCargo.style.whiteSpace = 'pre-line';
                }
                if (assinantePortaria) {
                    assinantePortaria.textContent = portariaAss;
                }
                assinanteBloco.classList.remove('d-none');
            } else if (assinanteBloco) {
                assinanteBloco.classList.add('d-none');
            }

            const link = atestado.link_conferencia || '';
            if (link) {
                elConferencia.innerHTML =
                    'Documento assinado digitalmente. Para conferir a autenticidade da assinatura, acesse: '
                    + '<a href="' + escapeHtml(link) + '" target="_blank" rel="noopener">'
                    + escapeHtml(link) + '</a>';
                elConferencia.classList.remove('d-none');
            }

            if (dadosAtuais && dadosAtuais.id) {
                pdfLink.href = pdfBase + '?id=' + encodeURIComponent(String(dadosAtuais.id));
                pdfLink.classList.remove('d-none');
            }

            if (btnAssinar) {
                btnAssinar.classList.remove('d-none');
                btnAssinar.disabled = false;
                btnAssinar.textContent = 'Assinar novamente';
                btnAssinar.dataset.renovar = '1';
            }
        }

        function abrir(dados) {
            dadosAtuais = dados;
            limparNumero();

            const nome = valorOu('---', dados.nome);
            const matricula = valorOu('---', dados.matricula);
            const ingresso = valorOu('---', dados.ingresso);
            const curso = valorOu('---', dados.curso);
            const periodo = valorOu('---', dados.periodo);

            texto.textContent =
                'Atestamos, para os devidos fins, que o(a) aluno(a) '
                + nome
                + ', matrícula nº '
                + matricula
                + ', com ingresso em '
                + ingresso
                + ', no curso '
                + curso
                + ' obteve, no semestre letivo '
                + periodo
                + ', a frequência abaixo discriminada:';

            tbody.innerHTML = '';
            const discs = Array.isArray(dados.disciplinas) ? dados.disciplinas : [];
            discs.forEach(function (d) {
                const tr = document.createElement('tr');
                tr.innerHTML =
                    '<td>' + escapeHtml(periodo) + '</td>' +
                    '<td>' + (d.codigo
                        ? '<code>' + escapeHtml(d.codigo) + '</code>'
                        : '<span class="text-secondary">—</span>') + '</td>' +
                    '<td>' + escapeHtml(d.nome || '') + '</td>' +
                    '<td class="text-end">' + fmtFreqDiscHtml(d) + '</td>';
                tbody.appendChild(tr);
            });

            if (dados.atestado) {
                aplicarAtestado(dados.atestado);
            }

            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }

        if (btnAssinar) {
            btnAssinar.addEventListener('click', function () {
            if (!dadosAtuais || !dadosAtuais.id) {
                return;
            }

            const renovar = btnAssinar.dataset.renovar === '1';
            if (renovar && !window.confirm(
                'Assinar novamente? Será gerado um novo número e uma nova data. '
                + 'O link de conferência anterior continuará válido para o documento antigo.'
            )) {
                return;
            }

            btnAssinar.disabled = true;
            btnAssinar.textContent = 'Assinando…';

            const corpo = new FormData();
            corpo.append('id', String(dadosAtuais.id));
            if (renovar) {
                corpo.append('renovar', '1');
            }

            fetch(assinarUrl, {
                method: 'POST',
                body: corpo,
                credentials: 'same-origin'
            }).then(function (resp) {
                return resp.json().then(function (json) {
                    return { okHttp: resp.ok, json: json };
                });
            }).then(function (resultado) {
                if (!resultado.json || !resultado.json.ok || !resultado.json.atestado) {
                    throw new Error((resultado.json && resultado.json.erro) || 'Falha ao assinar.');
                }
                dadosAtuais.atestado = resultado.json.atestado;
                aplicarAtestado(resultado.json.atestado);

                const linha = document.querySelector(
                    '.linha-passe-livre[data-id="' + String(dadosAtuais.id) + '"]'
                );
                if (dadosPorId[dadosAtuais.id]) {
                    dadosPorId[dadosAtuais.id].atestado = resultado.json.atestado;
                }
                if (linha) {
                    linha.classList.add('is-assinado');
                    linha.setAttribute('title', 'Assinado');
                    const badge = linha.querySelector('.numero-atestado-linha');
                    const numeroNovo = resultado.json.atestado.numero_formatado
                        || (resultado.json.atestado.numero + '/' + resultado.json.atestado.ano);
                    if (badge) {
                        const numeroAntigo = badge.hidden ? '' : badge.textContent.trim().replace(/^Nº\s*/, '');
                        badge.textContent = 'Nº ' + numeroNovo;
                        badge.hidden = false;
                        const badgeAnteriores = linha.querySelector('.numeros-anteriores-linha');
                        if (badgeAnteriores && numeroAntigo !== '' && numeroAntigo !== numeroNovo) {
                            const lista = (badgeAnteriores.dataset.numeros || '').split(',').filter(Boolean);
                            lista.push(numeroAntigo);
                            badgeAnteriores.dataset.numeros = lista.join(',');
                            badgeAnteriores.textContent = (lista.length > 1 ? 'anteriores: Nº ' : 'anterior: Nº ')
                                + lista.join(', ');
                            badgeAnteriores.hidden = false;
                        }
                    }
                }
            }).catch(function (err) {
                alert(err.message || 'Não foi possível assinar o documento.');
                btnAssinar.disabled = false;
                btnAssinar.textContent = renovar ? 'Assinar novamente' : 'Assinar';
            });
            });
        }

        const corpoTabela = document.getElementById('corpoPasseLivre');

        function abrirDaLinha(ev) {
            const linha = ev.target.closest('.linha-passe-livre');
            const dados = linha ? dadosPorId[linha.dataset.id] : null;
            if (dados) {
                abrir(dados);
            }
        }

        corpoTabela.addEventListener('click', abrirDaLinha);
        corpoTabela.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                abrirDaLinha(ev);
            }
        });
    });
    </script>
<?php endif; ?>
