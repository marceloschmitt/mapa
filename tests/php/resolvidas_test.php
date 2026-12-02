<?php
declare(strict_types=1);

/*
 * Alertas resolvidos por episódio (alarme_episodios): resolvido, em observação,
 * parcial, recaída, ações de cada episódio (ligadas pela chave do alarme ou sem
 * vínculo) e a página da tela Alarmes, num SQLite temporário.
 * Rodar na raiz do projeto: php tests/php/resolvidas_test.php
 */

chdir(dirname(__DIR__, 2));
require 'src/bootstrap.php';

use Mapa\Controllers\AlarmeController;
use Mapa\Core\Auth;
use Mapa\Core\Database;
use Mapa\Core\Env;
use Mapa\Models\AnalyticsRepository;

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

$pdo = Database::connection();
$pdo->exec("INSERT OR IGNORE INTO usuarios (id, username, nome, perfil) VALUES (1, 'admin', 'Admin', 'administrador')");
$pdo->exec("INSERT INTO cursos (id, nome_curso) VALUES (1, 'Curso A')");
for ($i = 1; $i <= 5; $i++) {
    $pdo->exec("INSERT INTO alunos (id, login, matricula, nome) VALUES ({$i}, 'a{$i}', 'M{$i}', 'Aluno {$i}')");
}
$pdo->exec("INSERT INTO coletas (id, executada_em, data_inicial, data_final, status) VALUES
            (1, '2026-09-01 20:00:00', '2026-08-03', '2026-12-18', 'completa'),
            (2, '2026-10-20 20:00:00', '2026-08-03', '2026-12-18', 'completa')");
$pdo->exec("INSERT INTO turmas (id_turma, codigo_disciplina, disciplina, nome_turma) VALUES (10, 'X', 'Cálculo', 'T1')");
// 1ª aula em 03/08: ações a partir de 03/09 contam (1 mês depois).
$pdo->exec("INSERT INTO turma_aulas (id_turma, data_aula) VALUES (10, '2026-08-03'), (10, '2026-08-04')");
for ($i = 1; $i <= 5; $i++) {
    $pdo->exec("INSERT INTO frequencia_curso (coleta_id, aluno_id, curso_id) VALUES (2, {$i}, 1)");
    $pdo->exec("INSERT INTO frequencia_disciplina (coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina, id_turma)
                VALUES (2, {$i}, 1, 'X', 'Cálculo', 10)");
}

// Linhas de alarme (snapshots) na coleta 1.
$alarme = $pdo->prepare(
    "INSERT INTO alarmes (id, coleta_id, aluno_id, curso_id, codigo_disciplina, disciplina, tipo, severidade,
                          mensagem, detalhe_json, id_turma)
     VALUES (:id, 1, :aluno, 1, 'X', 'Cálculo', :tipo, :sev, :msg, :det, 10)"
);
foreach ([
    [101, 1, 'percentual_baixo', 'alto', 'Frequência 64.3% (abaixo de 75%)', '{"percentual_frequencia": 64.3}'],
    [201, 2, 'faltas_3semanas', 'critico', 'Faltas em 3 semanas consecutivas na disciplina', '{"semanas_consecutivas": 3}'],
    [401, 4, 'percentual_baixo', 'alto', 'Frequência 70% (abaixo de 75%)', '{"percentual_frequencia": 70}'],
    [501, 5, 'percentual_baixo', 'critico', 'Frequência 42.9% (abaixo de 75%)', '{"percentual_frequencia": 42.9}'],
    [502, 5, 'faltas_3semanas', 'critico', 'Faltas em 3 semanas consecutivas na disciplina', '{"semanas_consecutivas": 3}'],
] as [$id, $aluno, $tipo, $sev, $msg, $det]) {
    $alarme->execute(['id' => $id, 'aluno' => $aluno, 'tipo' => $tipo, 'sev' => $sev, 'msg' => $msg, 'det' => $det]);
}

$episodio = $pdo->prepare(
    "INSERT INTO alarme_episodios (id, semestre_inicio, semestre_fim, aluno_id, curso_id, codigo_disciplina, disciplina,
        tipo, id_turma, numero, inicio, coleta_inicio, ultima_presenca, coleta_ultima, severidade_max, status,
        ausente_desde, desfecho, fim, recaida, recaiu, recaiu_em)
     VALUES (:id, '2026-08-03', '2026-12-18', :aluno, 1, 'X', 'Cálculo', :tipo, 10, :numero, :inicio, 1, :ultima, 1,
        'alto', :status, :ausente, :desfecho, :fim, :recaida, :recaiu, :recaiu_em)"
);
foreach ([
    // Aluno 1: resolvido em 22/09 e voltou em 13/10 (episódio 2 ativo).
    [1, 1, 'percentual_baixo', 1, '2026-09-01', '2026-09-20', 'encerrado', '2026-09-22', 'resolvido', '2026-09-22', 0, 1, '2026-10-13'],
    [2, 1, 'percentual_baixo', 2, '2026-10-13', '2026-10-20', 'ativo', null, null, null, 1, 0, null],
    // Aluno 2: 3 semanas sumiu em 15/10 (observação); frequência ainda ativa na disciplina: parcial.
    [3, 2, 'faltas_3semanas', 1, '2026-09-01', '2026-10-13', 'observacao', '2026-10-15', null, null, 0, 0, null],
    [4, 2, 'percentual_baixo', 1, '2026-09-01', '2026-10-20', 'ativo', null, null, null, 0, 0, null],
    // Aluno 3: ainda ativo, não entra.
    [5, 3, 'percentual_baixo', 1, '2026-09-01', '2026-10-20', 'ativo', null, null, null, 0, 0, null],
    // Aluno 4: resolvido, mas a única ação foi no 1º mês de aulas.
    [6, 4, 'percentual_baixo', 1, '2026-08-10', '2026-08-30', 'encerrado', '2026-09-01', 'resolvido', '2026-09-01', 0, 0, null],
    // Aluno 5: resolvido em 25/09 com três ações.
    [7, 5, 'percentual_baixo', 1, '2026-09-01', '2026-09-24', 'encerrado', '2026-09-25', 'resolvido', '2026-09-25', 0, 0, null],
    // Aluno 5: o mesmo aluno saiu de outro alarme por trancar (não entra).
    [8, 5, 'faltas_3semanas', 1, '2026-09-01', '2026-09-10', 'encerrado', '2026-09-11', 'trancou', '2026-09-11', 0, 0, null],
] as [$id, $aluno, $tipo, $numero, $inicio, $ultima, $status, $ausente, $desfecho, $fim, $recaida, $recaiu, $recaiuEm]) {
    $episodio->execute([
        'id' => $id, 'aluno' => $aluno, 'tipo' => $tipo, 'numero' => $numero, 'inicio' => $inicio,
        'ultima' => $ultima, 'status' => $status, 'ausente' => $ausente, 'desfecho' => $desfecho, 'fim' => $fim,
        'recaida' => $recaida, 'recaiu' => $recaiu, 'recaiu_em' => $recaiuEm,
    ]);
}

$contato = $pdo->prepare(
    "INSERT INTO contatos_aluno (id, aluno_id, curso_id, data_contato, canal, origem, codigo_disciplina)
     VALUES (:id, :aluno, 1, :data, :canal, :origem, :codigo)"
);
$vinculo = $pdo->prepare(
    "INSERT INTO contato_alarmes (contato_id, alarme_id, aluno_id, curso_id, codigo_disciplina, tipo)
     VALUES (:contato, :alarme, :aluno, 1, 'X', :tipo)"
);
foreach ([
    // [id, aluno, data, canal, codigo, vínculo (alarme, tipo) ou null]
    [11, 1, '2026-09-05', 'email_automatico', null, [101, 'percentual_baixo']],
    [12, 1, '2026-09-15', 'telefone', 'X', [101, 'percentual_baixo']],
    [21, 2, '2026-10-01', 'email_automatico', null, [201, 'faltas_3semanas']],
    [41, 4, '2026-08-20', 'email_automatico', null, [401, 'percentual_baixo']],
    [51, 5, '2026-09-05', 'email_automatico', null, [501, 'percentual_baixo']],
    [52, 5, '2026-09-10', 'whatsapp', null, null],                          // sem vínculo nem disciplina: conta
    [53, 5, '2026-09-12', 'telefone', 'Y', null],                           // outra disciplina: não conta
    [54, 5, '2026-09-11', 'email_automatico', null, [502, 'faltas_3semanas']], // outro tipo: não conta
    [55, 5, '2026-09-19', 'email_automatico', null, [501, 'percentual_baixo']], // reenvio
    [56, 5, '2026-10-01', 'email_automatico', null, [501, 'percentual_baixo']], // depois que sumiu: não conta
] as [$id, $aluno, $data, $canal, $codigo, $ligado]) {
    $contato->execute([
        'id' => $id, 'aluno' => $aluno, 'data' => $data, 'canal' => $canal,
        'origem' => $canal === 'email_automatico' ? 'automatico' : 'manual', 'codigo' => $codigo,
    ]);
    if ($ligado !== null) {
        $vinculo->execute(['contato' => $id, 'alarme' => $ligado[0], 'aluno' => $aluno, 'tipo' => $ligado[1]]);
    }
}

echo "== Linhas por episódio\n";
$repo = new AnalyticsRepository();
$linhas = $repo->alarmesResolvidos(2);
$porEpisodio = [];
foreach ($linhas as $linha) {
    $porEpisodio[(int)$linha['episodio_id']][] = $linha;
}
ksort($porEpisodio);
verificar('resolvidos e em observação, com ação depois do 1º mês', [1, 3, 7], array_keys($porEpisodio));
verificar('parcial quando a disciplina tem outro tipo ativo; recaída não deixa parcial', [
    1 => 'resolvido', 3 => 'parcialmente_resolvido', 7 => 'resolvido',
], array_map(static fn(array $l): string => (string)$l[0]['status_caso'], $porEpisodio));
verificar('ações do episódio: ligadas pela chave ou sem vínculo, só até sumir', [
    ['2026-09-05', 'email_automatico'], ['2026-09-10', 'whatsapp'], ['2026-09-19', 'email_automatico'],
], array_map(static fn(array $l): array => [(string)$l['enviado_em'], (string)$l['canal_email']], $porEpisodio[7]));
verificar('foto do alarme na coleta da ação; sem vínculo, sem foto', ['Frequência 42.9% (abaixo de 75%)', null], [
    $porEpisodio[7][0]['snapshot_mensagem'], $porEpisodio[7][1]['snapshot_mensagem'],
]);
verificar('dados do episódio', ['encerrado', '2026-09-22', '1', '2026-10-13'], [
    (string)$porEpisodio[1][0]['episodio_status'], (string)$porEpisodio[1][0]['episodio_ausente_desde'],
    (string)$porEpisodio[1][0]['episodio_recaiu'], (string)$porEpisodio[1][0]['episodio_recaiu_em'],
]);
verificar('só os parciais', [3], array_values(array_unique(array_map(
    static fn(array $l): int => (int)$l['episodio_id'],
    $repo->alarmesResolvidos(2, null, null, false, 'parcialmente_resolvido')
))));
verificar('outro curso: nada', [], $repo->alarmesResolvidos(2, [9]));
verificar('professor de X vê os alunos com episódio em X; de Z, ninguém', [3, 0], [
    count(array_unique(array_map(static fn(array $l): int => (int)$l['aluno_id'], $repo->alarmesResolvidos(2, null, ['X'], true)))),
    count($repo->alarmesResolvidos(2, null, ['Z'], true)),
]);
$pdo->exec("INSERT INTO alunos_trancados (coleta_id, aluno_id, curso_id, login, status_discente)
            VALUES (2, 2, 1, 'a2', 'TRANCADO')");
verificar('aluno que trancou sai da lista', [1, 7], array_values(array_unique(array_map(
    static fn(array $l): int => (int)$l['episodio_id'],
    $repo->alarmesResolvidos(2)
))));
$pdo->exec('DELETE FROM alunos_trancados');

echo "== Página da tela Alarmes\n";
set_error_handler(static function (int $nivel, string $mensagem, string $arquivo, int $linha): bool {
    throw new ErrorException($mensagem, 0, $nivel, $arquivo, $linha);
});
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$pagina = static function (array $get): string {
    Auth::login(['id' => 1, 'username' => 'admin', 'nome' => 'Admin', 'perfil' => 'administrador']);
    $_GET = $get;
    $_SERVER['REQUEST_URI'] = '/alarmes';
    ob_start();
    try {
        (new AlarmeController())->index();
    } finally {
        $html = (string)ob_get_clean();
    }

    return $html;
};
$resolvidas = $pagina(['status' => 'resolvidos']);
verificar('resolvidas: episódios do aluno 1 e 5, com datas e ações', [true, true, true, true, true, true, true], [
    str_contains($resolvidas, 'Aluno 1'),
    str_contains($resolvidas, 'Aluno 5'),
    str_contains($resolvidas, 'Resolvido em 22/09/2026'),
    str_contains($resolvidas, 'Voltou em 13/10/2026'),
    str_contains($resolvidas, '3 ações:'),
    str_contains($resolvidas, 'E-mail automático (reenvio)'),
    str_contains($resolvidas, 'WhatsApp'),
]);
verificar('canal certo na trilha (ligação não vira e-mail)', true, str_contains($resolvidas, 'Ligação telefônica'));
verificar('sem os parciais, os ativos e os do 1º mês', [false, false, false], [
    str_contains($resolvidas, 'Aluno 2'),
    str_contains($resolvidas, 'Aluno 3'),
    str_contains($resolvidas, 'Aluno 4'),
]);
$parciais = $pagina(['status' => 'parcialmente_resolvidos']);
verificar('parciais: o em observação do aluno 2', [true, true, true], [
    str_contains($parciais, 'Aluno 2'),
    str_contains($parciais, 'Em observação'),
    str_contains($parciais, 'Sumiu em 15/10/2026'),
]);
restore_error_handler();

echo "\n{$total} verificações, {$falhas} falha(s).\n";
exit($falhas > 0 ? 1 : 0);
