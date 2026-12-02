<?php
declare(strict_types=1);

namespace Mapa\Models;

use Mapa\Core\Database;
use PDO;

/**
 * Resultados dos alunos em risco, por curso e por disciplina (tela Resultados por
 * curso, só administrador). Três camadas, sempre por aluno no curso:
 *
 * - processo: o aluno com alarme crítico recebeu contato da equipe? em quantos dias?
 * - semestre: voltou a 75% de presença nas 2 semanas seguintes ao alarme e se manteve
 *   nas 2 seguintes (trajetoria em acompanhamento_alunos); recaída = voltou e caiu;
 * - final: reprovou por falta (preenchido no fechamento do semestre).
 *
 * Por disciplina, a mesma trajetória só na disciplina do alarme
 * (acompanhamento_disciplinas). Como apoio, os episódios de alarme do semestre
 * (alarme_episodios) por tipo: resolvidos, recaídas e ações até resolver.
 */
class ResultadosRepository
{
    /** Abaixo disto o percentual não aparece (variação por acaso grande demais). */
    public const MIN_ALUNOS = 20;

    /** Trajetórias que entram no denominador de "voltou e manteve". */
    public const TRAJETORIAS_MEDIDAS = ['voltou_manteve', 'voltou_recaiu', 'nao_voltou'];

    public const TIPOS = ['percentual_baixo', 'faltas_3semanas', 'faltas_4dias'];

    /** Faixas de ações até resolver (a última é "4 ou mais"). */
    public const FAIXAS_ACOES = [0, 1, 2, 3, 4];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connection();
    }

    /**
     * k de n, com o percentual só a partir de MIN_ALUNOS no denominador.
     *
     * @return array{k: int, n: int, pct: float|null}
     */
    public static function taxa(int $k, int $n): array
    {
        return ['k' => $k, 'n' => $n, 'pct' => $n >= self::MIN_ALUNOS ? 100.0 * $k / $n : null];
    }

    /** @param list<int> $valores */
    public static function mediana(array $valores): ?float
    {
        $n = count($valores);
        if ($n === 0) {
            return null;
        }
        sort($valores);

        return (float)($n % 2 === 1 ? $valores[intdiv($n, 2)] : ($valores[$n / 2 - 1] + $valores[$n / 2]) / 2);
    }

    /**
     * Agrega as linhas de alunos (ou de aluno × disciplina) em risco.
     *
     * @param list<array<string, mixed>> $linhas
     * @return array<string, mixed>
     */
    public static function agregar(array $linhas, int $totalAlunos): array
    {
        $contato = 0;
        $dias = [];
        $medidos = 0;
        $manteve = 0;
        $voltaram = 0;
        $recaiu = 0;
        $aguardando = 0;
        $comDesfecho = 0;
        $repFalta = 0;
        foreach ($linhas as $linha) {
            if (($linha['primeiro_equipe'] ?? null) !== null) {
                $contato++;
            }
            if (($linha['dias_equipe'] ?? null) !== null) {
                $dias[] = (int)$linha['dias_equipe'];
            }
            $trajetoria = (string)($linha['trajetoria'] ?? '');
            if ($trajetoria === '') {
                $aguardando++;
            }
            if (in_array($trajetoria, self::TRAJETORIAS_MEDIDAS, true)) {
                $medidos++;
            }
            if ($trajetoria === 'voltou_manteve') {
                $manteve++;
            }
            if ($trajetoria === 'voltou_manteve' || $trajetoria === 'voltou_recaiu') {
                $voltaram++;
            }
            if ($trajetoria === 'voltou_recaiu') {
                $recaiu++;
            }
            if (($linha['rep_falta'] ?? null) !== null) {
                $comDesfecho++;
                $repFalta += (int)$linha['rep_falta'] === 1 ? 1 : 0;
            }
        }
        $emRisco = count($linhas);

        return [
            'alunos' => $totalAlunos,
            'em_risco' => $emRisco,
            'por_100' => $totalAlunos > 0 ? 100.0 * $emRisco / $totalAlunos : null,
            'contato_equipe' => self::taxa($contato, $emRisco),
            'dias_mediana' => self::mediana($dias),
            'dias_n' => count($dias),
            'voltou_manteve' => self::taxa($manteve, $medidos),
            'recaida' => self::taxa($recaiu, $voltaram),
            'aguardando' => $aguardando,
            'rep_falta' => self::taxa($repFalta, $comDesfecho),
        ];
    }

    /**
     * Por curso (e a linha de todos os cursos). Contato da equipe lido direto de
     * contatos_aluno: um contato registrado depois da análise já conta.
     *
     * @param list<int>|null $cursoIds
     * @return array{cursos: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function porCurso(int $execucaoId, string $inicio, ?array $cursoIds = null): array
    {
        [$sqlCurso, $params] = $this->filtroCursos($cursoIds, 'a.curso_id');
        $linhas = $this->consultar(
            'SELECT a.aluno_id, a.curso_id, a.risco_data, a.trajetoria, a.rep_falta,
                    ' . $this->sqlContatoEquipe('a') . '
             FROM acompanhamento_alunos a
             WHERE a.execucao_id = :execucao AND a.risco_tipo IS NOT NULL' . $sqlCurso,
            $params + ['execucao' => $execucaoId, 'inicio' => $inicio]
        );
        $totais = [];
        foreach ($this->consultar(
            "SELECT t.curso_id, t.total_alunos, c.nome_curso
             FROM acompanhamento_totais t
             JOIN cursos c ON c.id = t.curso_id
             WHERE t.execucao_id = :execucao AND t.codigo_disciplina = ''" . str_replace('a.curso_id', 't.curso_id', $sqlCurso),
            $params + ['execucao' => $execucaoId]
        ) as $row) {
            $totais[(int)$row['curso_id']] = ['total' => (int)$row['total_alunos'], 'nome' => (string)$row['nome_curso']];
        }

        $porCurso = [];
        foreach ($linhas as $linha) {
            $porCurso[(int)$linha['curso_id']][] = self::comDias($linha);
        }
        $nomes = $this->nomesCursos(array_keys($porCurso));
        $cursos = [];
        foreach ($totais + array_fill_keys(array_keys($porCurso), null) as $cursoId => $total) {
            $agregado = self::agregar($porCurso[$cursoId] ?? [], (int)($total['total'] ?? 0));
            $agregado['curso_id'] = (int)$cursoId;
            $agregado['nome_curso'] = (string)($total['nome'] ?? $nomes[$cursoId] ?? ('Curso ' . $cursoId));
            $cursos[] = $agregado;
        }
        usort($cursos, static fn(array $a, array $b): int => strcasecmp($a['nome_curso'], $b['nome_curso']));

        $todas = array_map([self::class, 'comDias'], $linhas);
        $totalGeral = array_sum(array_map(static fn(array $t): int => $t['total'], $totais));

        return ['cursos' => $cursos, 'total' => self::agregar($todas, $totalGeral)];
    }

    /**
     * Disciplinas de um curso: alunos com alarme crítico na disciplina, contato da
     * equipe (com o aluno, em qualquer disciplina) e a trajetória só na disciplina.
     * Reprovação por falta não é registrada por disciplina.
     *
     * @return list<array<string, mixed>>
     */
    public function porDisciplina(int $execucaoId, string $inicio, int $cursoId): array
    {
        $params = ['execucao' => $execucaoId, 'curso' => $cursoId, 'inicio' => $inicio];
        $porDisciplina = [];
        foreach ($this->consultar(
            'SELECT d.aluno_id, d.curso_id, d.codigo_disciplina, d.risco_data, d.trajetoria, NULL AS rep_falta,
                    ' . $this->sqlContatoEquipe('d') . '
             FROM acompanhamento_disciplinas d
             WHERE d.execucao_id = :execucao AND d.curso_id = :curso',
            $params
        ) as $linha) {
            $porDisciplina[(string)$linha['codigo_disciplina']][] = self::comDias($linha);
        }

        $saida = [];
        foreach ($this->consultar(
            "SELECT t.codigo_disciplina, t.disciplina, t.total_alunos, g.semestre_oferta
             FROM acompanhamento_totais t
             LEFT JOIN disciplina_grade g ON g.codigo_disciplina = t.codigo_disciplina AND g.curso_id = t.curso_id
             WHERE t.execucao_id = :execucao AND t.curso_id = :curso AND t.codigo_disciplina <> ''",
            ['execucao' => $execucaoId, 'curso' => $cursoId]
        ) as $row) {
            $codigo = (string)$row['codigo_disciplina'];
            $agregado = self::agregar($porDisciplina[$codigo] ?? [], (int)$row['total_alunos']);
            unset($porDisciplina[$codigo]);
            $saida[] = $agregado + [
                'codigo_disciplina' => $codigo,
                'disciplina' => (string)($row['disciplina'] ?? $codigo),
                'semestre_oferta' => (string)($row['semestre_oferta'] ?? ''),
            ];
        }
        // Disciplina com alarme sem total gravado (ex.: só em coleta antiga do aluno).
        foreach ($porDisciplina as $codigo => $linhas) {
            $saida[] = self::agregar($linhas, 0) + [
                'codigo_disciplina' => (string)$codigo,
                'disciplina' => (string)$codigo,
                'semestre_oferta' => '',
            ];
        }
        usort($saida, static function (array $a, array $b): int {
            return [$b['em_risco'] > 0, $b['por_100'] ?? -1, $a['disciplina']]
                <=> [$a['em_risco'] > 0, $a['por_100'] ?? -1, $b['disciplina']];
        });

        return $saida;
    }

    /**
     * Antes do MAPA (referencia_historica_alunos, com_mapa = 0), com a mesma regra
     * de risco simulada: alunos em risco por 100, voltou e manteve, recaída e
     * reprovação por falta. Null sem semestres de referência gravados.
     *
     * @param list<int>|null $cursoIds
     * @return array<string, mixed>|null
     */
    public function referencia(?array $cursoIds = null): ?array
    {
        [$sqlCurso, $params] = $this->filtroCursos($cursoIds, 'curso_id');
        $rows = $this->consultar(
            "SELECT periodo, COUNT(*) AS alunos,
                    SUM(CASE WHEN risco_tipo IS NOT NULL THEN 1 ELSE 0 END) AS em_risco,
                    SUM(CASE WHEN risco_tipo IS NOT NULL AND trajetoria IN ('voltou_manteve', 'voltou_recaiu', 'nao_voltou')
                             THEN 1 ELSE 0 END) AS medidos,
                    SUM(CASE WHEN risco_tipo IS NOT NULL AND trajetoria = 'voltou_manteve' THEN 1 ELSE 0 END) AS manteve,
                    SUM(CASE WHEN risco_tipo IS NOT NULL AND trajetoria IN ('voltou_manteve', 'voltou_recaiu')
                             THEN 1 ELSE 0 END) AS voltaram,
                    SUM(CASE WHEN risco_tipo IS NOT NULL AND trajetoria = 'voltou_recaiu' THEN 1 ELSE 0 END) AS recaiu,
                    SUM(CASE WHEN risco_tipo IS NOT NULL AND rep_falta = 1 THEN 1 ELSE 0 END) AS rep_falta
             FROM referencia_historica_alunos
             WHERE com_mapa = 0" . $sqlCurso . '
             GROUP BY periodo
             ORDER BY periodo',
            $params
        );
        if ($rows === []) {
            return null;
        }

        $soma = static fn(string $campo): int => array_sum(array_map(static fn(array $r): int => (int)$r[$campo], $rows));
        $alunos = $soma('alunos');
        $emRisco = $soma('em_risco');

        return [
            'periodos' => array_map(static fn(array $r): string => (string)$r['periodo'], $rows),
            'alunos' => $alunos,
            'em_risco' => $emRisco,
            'por_100' => $alunos > 0 ? 100.0 * $emRisco / $alunos : null,
            'voltou_manteve' => self::taxa($soma('manteve'), $soma('medidos')),
            'recaida' => self::taxa($soma('recaiu'), $soma('voltaram')),
            'rep_falta' => self::taxa($soma('rep_falta'), $emRisco),
        ];
    }

    /**
     * Episódios de alarme do semestre da última coleta, por tipo: quantos, ainda
     * ativos, em observação, resolvidos (e quantos destes recaíram), outros desfechos;
     * entre os resolvidos, a mediana de dias até resolver e quantas ações tiveram.
     *
     * @param list<int>|null $cursoIds
     * @return array{tipos: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public function alarmesPorTipo(?array $cursoIds = null): array
    {
        [$sqlCurso, $params] = $this->filtroCursos($cursoIds, 'ep.curso_id');
        $rows = $this->consultar(
            "WITH semestre AS (
                SELECT COALESCE(data_inicial, '') AS inicio, COALESCE(data_final, '') AS fim
                FROM coletas
                WHERE status IS NULL OR status = 'completa'
                ORDER BY id DESC
                LIMIT 1
             )
             SELECT ep.tipo, ep.status, ep.desfecho, ep.recaiu, ep.acoes_auto, ep.acoes_equipe,
                    ep.inicio, ep.fim, ep.severidade_max
             FROM alarme_episodios ep
             JOIN semestre s ON ep.semestre_inicio = s.inicio AND ep.semestre_fim = s.fim
             WHERE 1 = 1" . $sqlCurso,
            $params
        );

        $vazio = static fn(): array => [
            'episodios' => 0, 'criticos' => 0, 'ativos' => 0, 'observacao' => 0, 'resolvidos' => 0,
            'recaiu' => 0, 'outros' => 0, 'dias' => [],
            'acoes' => array_fill_keys(self::FAIXAS_ACOES, ['so_automaticas' => 0, 'com_equipe' => 0]),
        ];
        $tipos = [];
        foreach (self::TIPOS as $tipo) {
            $tipos[$tipo] = $vazio();
        }
        $total = $vazio();
        foreach ($rows as $row) {
            $tipo = (string)$row['tipo'];
            if (!isset($tipos[$tipo])) {
                $tipos[$tipo] = $vazio();
            }
            foreach ([&$tipos[$tipo], &$total] as &$grupo) {
                $grupo['episodios']++;
                $grupo['criticos'] += (string)$row['severidade_max'] === 'critico' ? 1 : 0;
                $status = (string)$row['status'];
                if ($status === 'ativo') {
                    $grupo['ativos']++;
                } elseif ($status === 'observacao') {
                    $grupo['observacao']++;
                } elseif ((string)$row['desfecho'] === 'resolvido') {
                    $grupo['resolvidos']++;
                    $grupo['recaiu'] += (int)$row['recaiu'] === 1 ? 1 : 0;
                    $dias = self::diasEntre((string)$row['inicio'], (string)$row['fim']);
                    if ($dias !== null) {
                        $grupo['dias'][] = $dias;
                    }
                    $acoes = (int)$row['acoes_auto'] + (int)$row['acoes_equipe'];
                    $faixa = min($acoes, max(self::FAIXAS_ACOES));
                    $grupo['acoes'][$faixa][(int)$row['acoes_equipe'] > 0 ? 'com_equipe' : 'so_automaticas']++;
                } else {
                    $grupo['outros']++;
                }
            }
            unset($grupo);
        }

        $fechar = static function (array $grupo): array {
            $grupo['dias_mediana'] = self::mediana($grupo['dias']);
            $grupo['recaida'] = self::taxa($grupo['recaiu'], $grupo['resolvidos']);
            unset($grupo['dias']);

            return $grupo;
        };

        return ['tipos' => array_map($fechar, $tipos), 'total' => $fechar($total)];
    }

    /** Dias de inicio a fim (AAAA-MM-DD), ou null. */
    private static function diasEntre(string $inicio, string $fim): ?int
    {
        if (trim($inicio) === '' || trim($fim) === '') {
            return null;
        }
        try {
            return (int)(new \DateTimeImmutable(substr($inicio, 0, 10)))
                ->diff(new \DateTimeImmutable(substr($fim, 0, 10)))->format('%r%a');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * dias_equipe: do alarme crítico ao 1º contato da equipe no dia dele ou depois.
     *
     * @param array<string, mixed> $linha
     * @return array<string, mixed>
     */
    private static function comDias(array $linha): array
    {
        $linha['dias_equipe'] = null;
        if (($linha['primeiro_equipe_depois'] ?? null) !== null && ($linha['risco_data'] ?? null) !== null) {
            $linha['dias_equipe'] = self::diasEntre((string)$linha['risco_data'], (string)$linha['primeiro_equipe_depois']);
        }

        return $linha;
    }

    /** Subconsultas do 1º contato da equipe (no semestre e a partir do alarme crítico). */
    private function sqlContatoEquipe(string $alias): string
    {
        return "(SELECT MIN(substr(c.data_contato, 1, 10)) FROM contatos_aluno c
                  WHERE c.aluno_id = {$alias}.aluno_id AND c.curso_id = {$alias}.curso_id
                    AND c.canal <> 'email_automatico' AND c.data_contato >= :inicio) AS primeiro_equipe,
                (SELECT MIN(substr(c.data_contato, 1, 10)) FROM contatos_aluno c
                  WHERE c.aluno_id = {$alias}.aluno_id AND c.curso_id = {$alias}.curso_id
                    AND c.canal <> 'email_automatico'
                    AND substr(c.data_contato, 1, 10) >= substr({$alias}.risco_data, 1, 10)) AS primeiro_equipe_depois";
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function nomesCursos(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        [$sql, $params] = $this->filtroCursos($ids, 'id');
        $nomes = [];
        foreach ($this->consultar('SELECT id, nome_curso FROM cursos WHERE 1 = 1' . $sql, $params) as $row) {
            $nomes[(int)$row['id']] = (string)$row['nome_curso'];
        }

        return $nomes;
    }

    /**
     * @param list<int>|null $cursoIds
     * @return array{0: string, 1: array<string, int>}
     */
    private function filtroCursos(?array $cursoIds, string $coluna): array
    {
        if ($cursoIds === null) {
            return ['', []];
        }
        if ($cursoIds === []) {
            return [' AND 1 = 0', []];
        }
        $placeholders = [];
        $params = [];
        foreach (array_values($cursoIds) as $i => $cursoId) {
            $placeholders[] = ':filtro_curso_' . $i;
            $params['filtro_curso_' . $i] = (int)$cursoId;
        }

        return [' AND ' . $coluna . ' IN (' . implode(', ', $placeholders) . ')', $params];
    }

    /**
     * Inteiros vão como PARAM_INT (comparados a colunas inteiras, um parâmetro
     * texto nunca é convertido pelo SQLite). Parâmetros que a consulta não usa
     * ficam de fora (o PDO recusa parâmetro sobrando).
     *
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function consultar(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        foreach ($params as $nome => $valor) {
            if (strpos($sql, ':' . $nome) === false) {
                continue;
            }
            $statement->bindValue($nome, $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();

        return $statement->fetchAll();
    }
}
