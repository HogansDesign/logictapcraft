<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

use InvalidArgumentException;
use PDO;
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Repositories\PracticeData;
use LogicTapcraft\Repositories\RuleRepository;
use Throwable;

/**
 * Rule hits over PDO (MySQL 8.4): the logictapcraft_rule_runs and logictapcraft_rule_hits tables the schema file builds,
 * in the database of the rules they count (each hit points at its rule, ON DELETE CASCADE).
 *
 * record() first holds a run sent to it (any port but php) to its own set (one indexed read of the rules its hits name; a run the
 * PHP engine computed itself is trusted), then writes the run and its hits in one transaction. A run keeps its set, engine, verdict, deciding sequence and time; never the result.
 * Runs are kept $keepDays days: a record whose run id is a multiple of PURGE_EVERY (ids counted by 1, MySQL's
 * auto_increment_increment; otherwise only reports purge), and every report(), first purges the older ones, at most PURGE_BATCH, oldest first, in a statement of its own (MySQL deletes their hits with them).
 * Every time is MySQL's own clock: a hit's hit_at is its run's ran_at, and the purge compares with NOW(3).
 *
 * report() reads the hits of the window (hit_at, indexed) grouped by rule, joined to the rules as they stand, and the
 * active rules with no hit in it (each by rule_hit_at).
 *
 * In a practice store, forStudent() holds both to one student's rules: a page's run names theirs alone, and the report
 * reads their rules and the runs that met one (a run that met no rule is nobody's, so it is not counted).
 */
final class RuleHitRepository implements StudentHitsInterface, RuleHitsReportInterface
{
    /** The student whose rules it counts (forStudent()); null for the whole store, which never names the student_email column. */
    private ?string $student = null;

    /**
     * @param int $keepDays the days a run is kept: whole days, 1 to LogicTapcraftConfig::MOST_KEEP_DAYS
     * @throws InvalidArgumentException when a table name is not a plain name, or $keepDays is out of range
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $runTable = 'logictapcraft_rule_runs',
        private readonly string $hitTable = 'logictapcraft_rule_hits',
        private readonly string $ruleTable = 'logictapcraft_rule',
        private readonly int $keepDays = self::KEEP_DAYS,
    ) {
        foreach ([$runTable, $hitTable, $ruleTable] as $name) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
                throw new InvalidArgumentException("Invalid table name: $name");
            }
        }
        if ($keepDays < 1 || $keepDays > LogicTapcraftConfig::MOST_KEEP_DAYS) {
            throw new InvalidArgumentException("Invalid keepDays: $keepDays (whole days, 1 to " . LogicTapcraftConfig::MOST_KEEP_DAYS . ')');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function forStudent(string $student): self
    {
        PracticeData::requireStudent($student);
        $theirs = clone $this;
        $theirs->student = $student;
        return $theirs;
    }

    /** The condition that holds the rules (r) to the student's; '' for the whole store. */
    private function mine(): string
    {
        return $this->student === null ? '' : ' AND r.student_email = :student_email';
    }

    /**
     * A read of the report, held to the student's rules where the statement asks mine().
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->student === null ? [] : ['student_email' => $this->student]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function record(Run $run): void
    {
        $hits = $run->hits();
        if ($hits !== [] && $run->port !== 'php') {
            $this->refuseStrangers($run, $hits);
        }
        $by = $run->conclusionBy();

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO `{$this->runTable}` (type, area, port, success, conclusion_by, elapsed_us)
                 VALUES (:type, :area, :port, :success, :conclusion_by, :elapsed_us)"
            )->execute([
                'type' => $run->type, 'area' => $run->area, 'port' => $run->port, 'success' => $run->success ? 1 : 0,
                'conclusion_by' => $by === null ? null : self::decimal($by), 'elapsed_us' => $run->elapsedUs,
            ]);
            $runId = (int) $this->pdo->lastInsertId();
            if ($hits !== []) {
                $ranAt = $this->pdo->prepare("SELECT ran_at FROM `{$this->runTable}` WHERE id = :run");
                $ranAt->execute(['run' => $runId]);
                $hitAt = (string) $ranAt->fetchColumn();
                // Positional, each row its own: a named placeholder may not repeat under native prepares.
                $params = [];
                foreach ($hits as $hit) {
                    array_push($params, $runId, $hit->ruleId, $run->type, $run->area, $hit->sequence, $hit->outcome, $hit->blocked ? 1 : 0,
                        $hit->subRule === null ? null : self::decimal($hit->subRule), $hit->subOutcome, $hit->elapsedUs, $hitAt);
                }
                $this->pdo->prepare(
                    "INSERT INTO `{$this->hitTable}` (run_id, rule_id, type, area, sequence, outcome, blocked, sub_rule, sub_outcome, elapsed_us, hit_at)
                     VALUES " . implode(', ', array_fill(0, count($hits), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'))
                )->execute($params);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // The purge, outside the run's transaction, on one run in PURGE_EVERY: a slow purge never holds the run's rows.
        if ($runId % self::PURGE_EVERY === 0) {
            try {
                $this->purge();
            } catch (Throwable $e) {
                throw new PurgeFailedException('The run was recorded; the runs past keepDays could not be cleared', 0, $e);
            }
        }
    }

    /**
     * Refuses a page's run whose hits name a rule that is not of its own set (or no rule at all): a page can say what
     * it decided, never which rules it decided with. The server's own runs name the rows it evaluated: never asked,
     * so a set served from the rule cache after a rule moved still records.
     *
     * @param non-empty-list<Hit> $hits
     * @throws InvalidArgumentException naming the rules
     */
    private function refuseStrangers(Run $run, array $hits): void
    {
        $ids = array_values(array_unique(array_map(static fn(Hit $hit): int => $hit->ruleId, $hits)));
        $known = $this->pdo->prepare(
            "SELECT id FROM `{$this->ruleTable}` WHERE type = ? AND area = ? AND id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')'
            . ($this->student === null ? '' : ' AND student_email = ?')
        );
        $known->execute([$run->type, $run->area, ...$ids, ...($this->student === null ? [] : [$this->student])]);
        $strangers = array_values(array_diff($ids, array_map(intval(...), $known->fetchAll(PDO::FETCH_COLUMN))));
        if ($strangers !== []) {
            sort($strangers);
            throw new InvalidArgumentException('Invalid run: ' . (count($strangers) === 1 ? 'rule ' . $strangers[0] . ' is not a rule' : 'rules ' . implode(', ', $strangers) . ' are not rules')
                . " of its set, {$run->type} · {$run->area}: nothing was recorded");
        }
    }

    /** Clears the runs older than keepDays, at most PURGE_BATCH of them, oldest first; their hits go with them. */
    private function purge(): void
    {
        $purge = $this->pdo->prepare(
            "DELETE FROM `{$this->runTable}` WHERE ran_at < NOW(3) - INTERVAL :days DAY ORDER BY ran_at LIMIT " . self::PURGE_BATCH
        );
        $purge->bindValue('days', $this->keepDays, PDO::PARAM_INT);
        $purge->execute();
    }

    public function report(int $days): array
    {
        self::requireDays($days);
        $this->purge();
        $since = "NOW(3) - INTERVAL $days DAY";

        $window = $this->rows($this->student === null
            ? "SELECT COUNT(*) AS runs, (SELECT MIN(ran_at) FROM `{$this->runTable}`) AS recording_since FROM `{$this->runTable}` WHERE ran_at >= $since"
            : "SELECT COUNT(DISTINCT IF(h.hit_at >= $since, h.run_id, NULL)) AS runs, MIN(h.hit_at) AS recording_since
               FROM `{$this->hitTable}` h JOIN `{$this->ruleTable}` r ON r.id = h.rule_id WHERE 1 = 1{$this->mine()}")[0];
        $neverCount = (int) $this->rows("SELECT COUNT(*) AS n FROM `{$this->ruleTable}` r WHERE r.active = 1{$this->mine()} AND " . $this->noHitSince($since))[0]['n'];
        $never = $this->rows(
            "SELECT r.id, r.type, r.area, r.sequence, r.description FROM `{$this->ruleTable}` r WHERE r.active = 1{$this->mine()} AND " . $this->noHitSince($since)
            . ' ORDER BY r.type, r.area, r.sequence LIMIT ' . self::MOST_ROWS
        );

        $rules = array_map(self::ruleRow(...), $this->rows(
            "SELECT h.rule_id, r.type, r.area, r.sequence, COUNT(*) AS hits, SUM(h.outcome = 'PASS') AS passed, SUM(h.outcome = 'FAIL') AS failed,
                    SUM(h.outcome = 'DROPPED') AS dropped, SUM(h.blocked) AS blocked, ROUND(AVG(h.elapsed_us)) AS avg_us, MAX(h.elapsed_us) AS max_us
             FROM `{$this->hitTable}` h JOIN `{$this->ruleTable}` r ON r.id = h.rule_id
             WHERE h.hit_at >= $since{$this->mine()} GROUP BY h.rule_id, r.type, r.area, r.sequence"
        ));
        $byRule = array_column($rules, null, 'rule_id');

        /** @var array<int, array{sub_rule: float, sub_outcome: string, count: int, sub_failures: int}> $firstMisses the top sub-rule under each rule */
        $firstMisses = [];
        foreach ($this->pdo->query(
            "SELECT h.rule_id, h.sub_rule, h.sub_outcome, COUNT(*) AS n FROM `{$this->hitTable}` h
             WHERE h.hit_at >= $since AND h.sub_rule IS NOT NULL GROUP BY h.rule_id, h.sub_rule, h.sub_outcome ORDER BY h.rule_id, n DESC, h.sub_rule"
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['rule_id'];
            if (!isset($byRule[$id])) {
                continue;
            }
            if (!isset($firstMisses[$id])) {
                $firstMisses[$id] = ['sub_rule' => (float) $row['sub_rule'], 'sub_outcome' => (string) $row['sub_outcome'], 'count' => (int) $row['n'], 'sub_failures' => 0];
            }
            $firstMisses[$id]['sub_failures'] += (int) $row['n'];
        }

        $top = static function (array $rows, callable $key): array {
            usort($rows, static fn(array $a, array $b): int => $key($b) <=> $key($a)
                ?: RuleRepository::inSetOrder($a['type'], $a['area'], $a['sequence'], $b['type'], $b['area'], $b['sequence']));
            return array_slice($rows, 0, self::MOST_ROWS);
        };
        $pick = static fn(array $r, array $keys): array => array_intersect_key($r, array_flip(['rule_id', 'type', 'area', 'sequence', ...$keys]));

        return [
            'days' => $days,
            'runs' => (int) $window['runs'],
            'hits' => array_sum(array_column($rules, 'hits')),
            'recording_since' => $window['recording_since'] === null ? null : (string) $window['recording_since'],
            'never_met' => ['count' => $neverCount, 'rules' => array_map(static fn(array $r): array => [
                'rule_id' => (int) $r['id'], 'type' => (string) $r['type'], 'area' => (string) $r['area'], 'sequence' => (int) $r['sequence'],
                'description' => $r['description'] === null ? null : (string) $r['description'],
            ], $never)],
            'met_hardest' => array_map(static fn(array $r): array => $pick($r, ['hits', 'passed', 'failed', 'dropped']), $top($rules, static fn(array $r): int => $r['hits'])),
            'blocking_most' => array_map(static fn(array $r): array => $pick($r, ['hits', 'blocked']),
                $top(array_values(array_filter($rules, static fn(array $r): bool => $r['blocked'] > 0)), static fn(array $r): int => $r['blocked'])),
            'failing_sub_rules' => $top(array_map(static fn(int $id): array => $pick($byRule[$id], ['passed']) + $firstMisses[$id], array_keys($firstMisses)),
                static fn(array $r): int => $r['count']),
            'slowest' => array_map(static fn(array $r): array => $pick($r, ['hits', 'avg_us', 'max_us']), $top($rules, static fn(array $r): int => $r['avg_us'])),
        ];
    }

    /** The condition that a rule (r) has no hit since $since: read by rule_hit_at. */
    private function noHitSince(string $since): string
    {
        return "NOT EXISTS (SELECT 1 FROM `{$this->hitTable}` h WHERE h.rule_id = r.id AND h.hit_at >= $since)";
    }

    /**
     * A grouped row with its numbers as numbers.
     *
     * @param array<string, mixed> $row
     * @return array{rule_id: int, type: string, area: string, sequence: int, hits: int, passed: int, failed: int, dropped: int, blocked: int, avg_us: int, max_us: int}
     */
    private static function ruleRow(array $row): array
    {
        return [
            'rule_id' => (int) $row['rule_id'], 'type' => (string) $row['type'], 'area' => (string) $row['area'], 'sequence' => (int) $row['sequence'],
            'hits' => (int) $row['hits'], 'passed' => (int) $row['passed'], 'failed' => (int) $row['failed'], 'dropped' => (int) $row['dropped'],
            'blocked' => (int) $row['blocked'], 'avg_us' => (int) $row['avg_us'], 'max_us' => (int) $row['max_us'],
        ];
    }

    private static function requireDays(int $days): void
    {
        if ($days < 1 || $days > LogicTapcraftConfig::MOST_KEEP_DAYS) {
            throw new InvalidArgumentException("Invalid days: $days (whole days, 1 to " . LogicTapcraftConfig::MOST_KEEP_DAYS . ')');
        }
    }

    /** A sequence as the decimal(6,3) column takes it: "5", "5.300". */
    private static function decimal(int|float $sequence): string
    {
        return is_int($sequence) ? (string) $sequence : sprintf('%.3F', $sequence);
    }
}
