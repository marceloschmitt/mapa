<?php
declare(strict_types=1);

/*
 * Tela "Resultados por curso": agregados por curso e por disciplina, referência
 * antes do MAPA, alarmes por tipo (resolução e ações) e a página (só administrador),
 * num SQLite temporário.
 * Rodar na raiz do projeto: php tests/php/resultados_test.php
 */

chdir(dirname(__DIR__, 2));
require 'src/bootstrap.php';

use Mapa\Controllers\AcompanhamentoController;
use Mapa\Controllers\ResultadosController;
use Mapa\Core\Auth;
use Mapa\Core\Database;
use Mapa\Core\Env;
use Mapa\Models\ResultadosRepository;

$dbPath = tempnam(sys_get_temp_dir(), 'mapa_test_');
register_shutdown_function(static function () use ($dbPath): void {
    @unlink($dbPath);
});

$cache = new ReflectionProperty(Env::class, 'cache');
$cache->setAccessible(true);
$cache->setValue(null, ['DB_PATH' => $dbPath, 'EMAIL_SEND' => 'false']);

$falhas = 0;
$total = 0;

function verificar(string $nome, $esperado, $obtido): void
{
    global $falhas, $total;
    $total++;
    if ($esperado === $obtido) {
        echo "ok   {$nome}\n";
        return;
    }
    $falhas++;
    echo "FALHA {$nome}\n      esperado: " . var_export($esperado, true)
        . "\n      obtido:   " . var_export($obtido, true) . "\n";
}

echo "== Taxa e mediana\n";
verificar('percentual só a partir de 20', [null, 50.0], [
    ResultadosRepository::taxa(5, 10)['pct'], ResultadosRepository::taxa(10, 20)['pct'],
]);
verificar('mediana', [null, 3.0, 2.5], [
    ResultadosRepository::mediana([]), ResultadosRepository::mediana([5, 3, 1]), ResultadosRepository::mediana([4, 1, 2, 3]),
]);

$pdo = Database::connection();
$pdo->exec("INSERT OR IGNORE INTO usuarios (id, username, nome, perfil) VALUES (1, 'admin', 'Admin', 'administrador')");
$pdo->exec("INSERT INTO cursos (id, nome_curso) VALUES (1, 'Curso A'), (2, 'Curso B')");
for ($i = 1; $i <= 30; $i++) {
    $pdo->exec("INSERT INTO alunos (id, login, matricula, nome) VALUES ({$i}, 'a{$i}', 'M{$i}', 'Aluno {$i}')");
}
$pdo->exec("INSERT INTO coletas (id, executada_em, data_inicial, data_final, status)
            VALUES (1, '2026-11-01 20:00:00', '2026-08-03', '2026-12-18', 'completa')");
$pdo->exec("INSERT INTO acompanhamento_execucoes (id, coleta_id, periodo, data_inicio, data_corte, total_alunos)
            VALUES (1, 1, '2026/2', '2026-08-03', '2026-11-01', 110)");
$pdo->exec("INSERT INTO acompanhamento_totais (execucao_id, curso_id, codigo_disciplina, disciplina, total_alunos) VALUES
            (1, 1, '', NULL, 100), (1, 2, '', NULL, 10), (1, 1, 'X', 'Cálculo', 40), (1, 1, 'Y', 'Física', 30)");

// Curso A: 25 alunos com alarme crítico em 01/09 (10 voltaram e mantiveram, 5 recaíram,
// 8 não voltaram, 2 aguardando); curso B: 3.
$aluno = $pdo->prepare(
    "INSERT INTO acompanhamento_alunos (execucao_id, aluno_id, curso_id, risco_tipo, risco_data, trajetoria)
     VALUES (1, :aluno, :curso, 'percentual_baixo', '2026-09-01', :trajetoria)"
);
$trajetorias = array_merge(
    array_fill(0, 10, 'voltou_manteve'), array_fill(0, 5, 'voltou_recaiu'),
    array_fill(0, 8, 'nao_voltou'), array_fill(0, 2, null)
);
foreach ($trajetorias as $i => $trajetoria) {
    $aluno->execute(['aluno' => $i + 1, 'curso' => 1, 'trajetoria' => $trajetoria]);
}
foreach ([26, 27, 28] as $id) {
    $aluno->execute(['aluno' => $id, 'curso' => 2, 'trajetoria' => 'nao_voltou']);
}
// Aluno sem alarme crítico (só contatado): fora.
$pdo->exec("INSERT INTO acompanhamento_alunos (execucao_id, aluno_id, curso_id) VALUES (1, 29, 1)");

// Contatos da equipe: alunos 1 a 6 (2, 4, 6, 8, 10 e 12 dias depois do alarme), aluno 7 antes do
// alarme (conta como contato, não nos dias), aluno 8 só e-mail automático (não conta).
$contato = $pdo->prepare(
    "INSERT INTO contatos_aluno (aluno_id, curso_id, data_contato, canal, origem) VALUES (:aluno, 1, :data, :canal, 'manual')"
);
foreach ([1 => 2, 2 => 4, 3 => 6, 4 => 8, 5 => 10, 6 => 12] as $id => $dias) {
    $contato->execute(['aluno' => $id, 'data' => date('Y-m-d', strtotime("2026-09-01 +{$dias} days")), 'canal' => 'whatsapp']);
}
$contato->execute(['aluno' => 7, 'data' => '2026-08-25', 'canal' => 'telefone']);
$contato->execute(['aluno' => 8, 'data' => '2026-09-02', 'canal' => 'email_automatico']);

$disciplina = $pdo->prepare(
    "INSERT INTO acompanhamento_disciplinas (execucao_id, aluno_id, curso_id, codigo_disciplina, risco_tipo, risco_data, trajetoria)
     VALUES (1, :aluno, 1, 'X', 'percentual_baixo', '2026-09-01', :trajetoria)"
);
foreach ([1 => 'voltou_manteve', 2 => 'nao_voltou', 3 => 'voltou_recaiu'] as $id => $trajetoria) {
    $disciplina->execute(['aluno' => $id, 'trajetoria' => $trajetoria]);
}

echo "== Por curso\n";
$repo = new ResultadosRepository();
$porCurso = $repo->porCurso(1, '2026-08-03');
$a = $porCurso['cursos'][0];
verificar('cursos em ordem e alarme crítico por 100 alunos', [['Curso A', 25, 25.0], ['Curso B', 3, 30.0]], array_map(
    static fn(array $c): array => [$c['nome_curso'], $c['em_risco'], $c['por_100']],
    $porCurso['cursos']
));
verificar('contato da equipe (7 de 25) e mediana de dias (6 contatos depois do alarme)', [7, 25, 28.0, 7.0, 6], [
    $a['contato_equipe']['k'], $a['contato_equipe']['n'], $a['contato_equipe']['pct'], $a['dias_mediana'], $a['dias_n'],
]);
verificar('voltou e manteve: 10 de 23 medidos; 2 aguardando', [10, 23, 2], [
    $a['voltou_manteve']['k'], $a['voltou_manteve']['n'], $a['aguardando'],
]);
verificar('recaída: 5 dos 15 que voltaram (poucos para percentual)', [5, 15, null], [
    $a['recaida']['k'], $a['recaida']['n'], $a['recaida']['pct'],
]);
verificar('reprovação por falta só no fim do semestre', 0, $a['rep_falta']['n']);
verificar('todos os cursos', [110, 28, 7, 26], [
    $porCurso['total']['alunos'], $porCurso['total']['em_risco'],
    $porCurso['total']['contato_equipe']['k'], $porCurso['total']['voltou_manteve']['n'],
]);
$pdo->exec("UPDATE acompanhamento_alunos SET rep_falta = CASE WHEN aluno_id <= 12 THEN 1 ELSE 0 END WHERE curso_id = 1");
verificar('reprovação por falta depois do fechamento', [12, 25, 48.0], [
    $repo->porCurso(1, '2026-08-03')['cursos'][0]['rep_falta']['k'],
    $repo->porCurso(1, '2026-08-03')['cursos'][0]['rep_falta']['n'],
    $repo->porCurso(1, '2026-08-03')['cursos'][0]['rep_falta']['pct'],
]);

echo "== Por disciplina\n";
$disciplinas = $repo->porDisciplina(1, '2026-08-03', 1);
verificar('disciplinas com alarme primeiro; nome do total', [['X', 'Cálculo', 3, 7.5], ['Y', 'Física', 0, 0.0]], array_map(
    static fn(array $d): array => [$d['codigo_disciplina'], $d['disciplina'], $d['em_risco'], $d['por_100']],
    $disciplinas
));
verificar('trajetória na disciplina e contato com o aluno', [1, 3, 3, 1], [
    $disciplinas[0]['voltou_manteve']['k'], $disciplinas[0]['voltou_manteve']['n'],
    $disciplinas[0]['contato_equipe']['k'], $disciplinas[0]['recaida']['k'],
]);

echo "== Antes do MAPA\n";
verificar('sem semestres de referência', null, $repo->referencia());
$ref = $pdo->prepare(
    "INSERT INTO referencia_historica_alunos (periodo, com_mapa, curso_id, nome_curso, risco_tipo, trajetoria, rep_falta)
     VALUES (:periodo, :com_mapa, 1, 'Curso A', :risco, :trajetoria, :rep)"
);
foreach (array_merge(
    array_fill(0, 6, ['2025/2', 0, 'percentual_baixo', 'voltou_manteve', 0]),
    array_fill(0, 4, ['2025/2', 0, 'faltas_3semanas', 'nao_voltou', 1]),
    array_fill(0, 10, ['2025/2', 0, null, null, 0]),
    array_fill(0, 5, ['2026/2', 1, 'percentual_baixo', 'voltou_manteve', 0])
) as [$periodo, $comMapa, $risco, $trajetoria, $rep]) {
    $ref->execute(['periodo' => $periodo, 'com_mapa' => $comMapa, 'risco' => $risco, 'trajetoria' => $trajetoria, 'rep' => $rep]);
}
$referencia = $repo->referencia();
verificar('só semestres sem MAPA; por 100, voltou e manteve, reprovação', [['2025/2'], 20, 10, 50.0, 6, 10, 4], [
    $referencia['periodos'], $referencia['alunos'], $referencia['em_risco'], $referencia['por_100'],
    $referencia['voltou_manteve']['k'], $referencia['voltou_manteve']['n'], $referencia['rep_falta']['k'],
]);

echo "== Alarmes por tipo\n";
$episodio = $pdo->prepare(
    "INSERT INTO alarme_episodios (semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, tipo, numero,
        inicio, coleta_inicio, ultima_presenca, coleta_ultima, severidade_max, status, desfecho, fim, recaiu,
        acoes_auto, acoes_equipe)
     VALUES ('2026-08-03', '2026-12-18', :aluno, :curso, 'X', :tipo, 1, :inicio, 1, :inicio, 1, 'critico', :status,
        :desfecho, :fim, :recaiu, :auto, :equipe)"
);
foreach ([
    [1, 1, 'percentual_baixo', '2026-09-01', 'encerrado', 'resolvido', '2026-09-11', 0, 0, 0],
    [2, 1, 'percentual_baixo', '2026-09-01', 'encerrado', 'resolvido', '2026-09-21', 1, 2, 0],
    [3, 1, 'percentual_baixo', '2026-09-01', 'encerrado', 'resolvido', '2026-10-01', 0, 3, 2],
    [4, 1, 'percentual_baixo', '2026-09-01', 'ativo', null, null, 0, 1, 0],
    [5, 1, 'faltas_3semanas', '2026-09-01', 'observacao', null, null, 0, 1, 0],
    [6, 1, 'faltas_3semanas', '2026-09-01', 'encerrado', 'trancou', '2026-09-05', 0, 0, 0],
    [26, 2, 'faltas_3semanas', '2026-09-01', 'encerrado', 'resolvido', '2026-09-05', 0, 1, 0],
] as [$id, $curso, $tipo, $inicio, $status, $desfecho, $fim, $recaiu, $auto, $equipe]) {
    $episodio->execute([
        'aluno' => $id, 'curso' => $curso, 'tipo' => $tipo, 'inicio' => $inicio, 'status' => $status,
        'desfecho' => $desfecho, 'fim' => $fim, 'recaiu' => $recaiu, 'auto' => $auto, 'equipe' => $equipe,
    ]);
}
$alarmes = $repo->alarmesPorTipo();
$pb = $alarmes['tipos']['percentual_baixo'];
verificar('frequência baixa: 4 episódios, 1 ativo, 3 resolvidos (1 recaiu), mediana 20 dias', [4, 1, 3, 1, 20.0], [
    $pb['episodios'], $pb['ativos'], $pb['resolvidos'], $pb['recaiu'], $pb['dias_mediana'],
]);
verificar('ações até resolver: 0, 2 automáticas e 5 com equipe', [1, 1, 1], [
    $pb['acoes'][0]['so_automaticas'], $pb['acoes'][2]['so_automaticas'], $pb['acoes'][4]['com_equipe'],
]);
verificar('3 semanas: observação, outro desfecho e um resolvido', [1, 1, 1], [
    $alarmes['tipos']['faltas_3semanas']['observacao'],
    $alarmes['tipos']['faltas_3semanas']['outros'],
    $alarmes['tipos']['faltas_3semanas']['resolvidos'],
]);
verificar('filtro de curso', [6, 1], [
    $repo->alarmesPorTipo([1])['total']['episodios'], $repo->alarmesPorTipo([2])['total']['episodios'],
]);

echo "== Página\n";
set_error_handler(static function (int $nivel, string $mensagem, string $arquivo, int $linha): bool {
    throw new ErrorException($mensagem, 0, $nivel, $arquivo, $linha);
});
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$render = static function (object $controller, array $usuario, array $get, string $uri): string {
    Auth::login($usuario);
    $_GET = $get;
    $_SERVER['REQUEST_URI'] = $uri;
    ob_start();
    try {
        $controller->index();
    } finally {
        $html = (string)ob_get_clean();
    }

    return $html;
};
$admin = ['id' => 1, 'username' => 'admin', 'nome' => 'Admin', 'perfil' => 'administrador'];
$html = $render(new ResultadosController(), $admin, [], '/resultados');
verificar('admin: cursos, referência, apoio e como ler', [true, true, true, true, true, true], [
    str_contains($html, 'Resultados dos alunos em risco'),
    str_contains($html, 'Curso A'),
    str_contains($html, 'Antes do MAPA'),
    str_contains($html, 'Ações até resolver'),
    str_contains($html, 'Como ler'),
    str_contains($html, '/resultados/gerar'),
]);
verificar('menu do admin tem o item', true, str_contains($html, 'Resultados por curso'));
$curso = $render(new ResultadosController(), $admin, ['curso' => '1'], '/resultados');
verificar('curso escolhido: disciplinas dele', [true, true], [
    str_contains($curso, 'Disciplinas de Curso A'),
    str_contains($curso, 'Cálculo'),
]);
$geral = $render(
    new AcompanhamentoController(),
    ['id' => 1, 'username' => 'geral', 'nome' => 'Geral', 'perfil' => 'geral'],
    [],
    '/acompanhamento'
);
verificar('menu de quem não é admin não mostra o item', false, str_contains($geral, 'Resultados por curso'));
$pdo->exec('DELETE FROM acompanhamento_execucoes');
$vazia = $render(new ResultadosController(), $admin, [], '/resultados');
verificar('sem análise', true, str_contains($vazia, 'Nenhuma análise gerada ainda'));
restore_error_handler();

echo "\n{$total} verificações, {$falhas} falha(s).\n";
exit($falhas > 0 ? 1 : 0);
