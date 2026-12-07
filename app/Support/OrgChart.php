<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organization chart shared code (was orgchart_lib.php).
 * Used by orgchart_view, api/get_orgchart and admin/orgchart_manager.
 *
 * To change level names or colours, edit LEVELS below: the chart, the legend
 * and the admin forms all read from it.
 */
final class OrgChart
{
    public const LEVELS = [
        1 => ['label' => 'CEO / C-Suite',  'short' => 'CEO',         'color' => '#76bc21'],
        2 => ['label' => 'Director',       'short' => 'Director',    'color' => '#f59e0b'],
        3 => ['label' => 'Senior Head',    'short' => 'Sr. Head',    'color' => '#8b5cf6'],
        4 => ['label' => 'Head',           'short' => 'Head',        'color' => '#3b82f6'],
        5 => ['label' => 'Senior Manager', 'short' => 'Sr. Manager', 'color' => '#06b6d4'],
        6 => ['label' => 'Manager',        'short' => 'Manager',     'color' => '#14b8a6'],
        7 => ['label' => 'Supervisor',     'short' => 'Supervisor',  'color' => '#6366f1'],
        8 => ['label' => 'Staff',          'short' => 'Staff',       'color' => '#64748b'],
    ];

    /** Folder (under public/) where employee photos are stored. */
    public const PHOTO_DIR = 'uploads/employees/';

    /** json_encode flags for data embedded in a <script> block. */
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

    /** Clamp any number to a valid level (1-8). */
    public static function level($level): int
    {
        return max(1, min(8, (int) $level));
    }

    /** Default label of a level, e.g. 4 => "Head". */
    public static function levelLabel(int $level): string
    {
        return self::LEVELS[self::level($level)]['label'];
    }

    /**
     * URL of the value stored in employees.photo, built with asset() so it works in a subfolder.
     * Handles plain file names ("abc.jpg"), stored paths ("uploads/employees/abc.jpg") and full URLs.
     */
    public static function photoUrl(?string $photo): string
    {
        $photo = trim((string) $photo);
        if ($photo === '') {
            return '';
        }
        if (preg_match('#^(https?:)?//#i', $photo)) {
            return $photo;
        }
        $photo = ltrim(str_replace('\\', '/', $photo), '/');

        return str_contains($photo, '/') ? kc_asset($photo) : kc_upload_url($photo, self::PHOTO_DIR);
    }

    /**
     * All active org chart entries (active employees only), ordered for display,
     * keyed by the names the front end expects.
     */
    public static function nodes(): array
    {
        $result = DB::select('
            SELECT os.id AS org_id, os.employee_id, os.parent_id, os.level, os.level_label, os.sort_order,
                   e.employee_code, e.full_name, e.email, e.phone, e.extension, e.mobile,
                   e.photo, e.department, e.position, e.join_date,
                   c.id AS company_id, c.name AS company_name
            FROM orgchart_structure os
            INNER JOIN employees e ON e.id = os.employee_id
            LEFT JOIN companies c ON c.id = e.company_id
            WHERE os.status = 1 AND e.status = 1
            ORDER BY os.level ASC, os.sort_order ASC, e.full_name ASC');

        $rows = [];
        foreach ($result as $r) {
            $level = self::level($r['level']);
            $rows[] = [
                'org_id' => (int) $r['org_id'],
                'employee_id' => (int) $r['employee_id'],
                'parent_id' => $r['parent_id'] !== null ? (int) $r['parent_id'] : null,
                'level' => $level,
                'level_label' => ($r['level_label'] ?? '') !== '' ? $r['level_label'] : self::LEVELS[$level]['label'],
                'sort_order' => (int) $r['sort_order'],
                'employee_code' => (string) $r['employee_code'],
                'full_name' => (string) $r['full_name'],
                'position' => (string) ($r['position'] ?? ''),
                'department' => (string) ($r['department'] ?? ''),
                'company_id' => $r['company_id'] !== null ? (int) $r['company_id'] : null,
                'company_name' => (string) ($r['company_name'] ?? ''),
                'email' => (string) ($r['email'] ?? ''),
                'phone' => (string) ($r['phone'] ?? ''),
                'extension' => (string) ($r['extension'] ?? ''),
                'mobile' => (string) ($r['mobile'] ?? ''),
                'join_date' => (string) ($r['join_date'] ?? ''),
                'photo' => self::photoUrl($r['photo']),
            ];
        }

        // A manager who left (inactive) or was removed would leave reportees pointing
        // at nobody. Show those reportees as top level instead of hiding them.
        $ids = array_flip(array_column($rows, 'employee_id'));
        foreach ($rows as &$row) {
            if ($row['parent_id'] !== null && ! isset($ids[$row['parent_id']])) {
                $row['orphan_of'] = $row['parent_id'];
                $row['parent_id'] = null;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Groups (orgchart_groups + orgchart_group_members): a named set of people who report to one person,
     * e.g. "ICT Committee" reporting to the CEO. Shown as a box under that person in the staff chart.
     * Tables are created only when missing (nothing existing is changed). Same SQL: database/sql/orgchart_groups.sql
     */
    public static function groupTableSql(): array
    {
        return [
            'orgchart_groups' => "CREATE TABLE `orgchart_groups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `leader_id` int(11) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ocg_status` (`status`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            'orgchart_group_members' => "CREATE TABLE `orgchart_group_members` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ocgm` (`group_id`, `employee_id`),
  CONSTRAINT `orgchart_group_members_group_fk` FOREIGN KEY (`group_id`) REFERENCES `orgchart_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];
    }

    public static function groupTablesExist(): bool
    {
        foreach (array_keys(self::groupTableSql()) as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /** Create any missing group table. Returns an error message, or null when all exist. */
    public static function ensureGroupTables(): ?string
    {
        try {
            foreach (self::groupTableSql() as $table => $sql) {
                if (! Schema::hasTable($table)) {
                    DB::statement($sql);
                }
            }

            return null;
        } catch (\Throwable $e) {
            report($e);

            return $e->getMessage();
        }
    }

    /**
     * Active groups with their leader ("reports to") and members, as person entries shaped like nodes().
     * People who are in the chart keep their chart level and title; others show as Staff.
     * Inactive employees are left out. $nodes is the result of nodes().
     */
    public static function groups(array $nodes): array
    {
        try {
            if (! self::groupTablesExist()) {
                return [];
            }
            $groups = DB::select('SELECT id, name, description, leader_id, sort_order FROM orgchart_groups WHERE status = 1 ORDER BY sort_order, name');
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
        if (! $groups) {
            return [];
        }
        $members = [];
        foreach (DB::select('SELECT m.group_id, m.employee_id FROM orgchart_group_members m
                JOIN employees e ON e.id = m.employee_id AND e.status = 1
                ORDER BY m.sort_order, e.full_name') as $m) {
            $members[(int) $m['group_id']][] = (int) $m['employee_id'];
        }

        $ids = [];
        foreach ($groups as $g) {
            if ($g['leader_id'] !== null) {
                $ids[] = (int) $g['leader_id'];
            }
        }
        foreach ($members as $list) {
            array_push($ids, ...$list);
        }
        $people = self::people($nodes, $ids);

        $out = [];
        foreach ($groups as $g) {
            $leaderId = $g['leader_id'] !== null ? (int) $g['leader_id'] : null;
            $list = [];
            foreach ($members[(int) $g['id']] ?? [] as $id) {
                if ($id !== $leaderId && isset($people[$id])) {
                    $list[] = $people[$id];
                }
            }
            $out[] = [
                'id' => (int) $g['id'],
                'name' => (string) $g['name'],
                'description' => (string) ($g['description'] ?? ''),
                'sort_order' => (int) $g['sort_order'],
                'leader' => $leaderId !== null ? ($people[$leaderId] ?? null) : null,
                'members' => $list,
            ];
        }

        return $out;
    }

    /** Person entries (same keys as nodes(), plus in_chart) for the given active employee ids, keyed by id. */
    private static function people(array $nodes, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $byId = array_column($nodes, null, 'employee_id');
        $out = [];
        $missing = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[$id] = $byId[$id] + ['in_chart' => true];
            } else {
                $missing[] = $id;
            }
        }
        if ($missing) {
            $rows = DB::select('SELECT e.id, e.employee_code, e.full_name, e.email, e.phone, e.extension, e.mobile,
                    e.photo, e.department, e.position, e.join_date, c.id AS company_id, c.name AS company_name
                FROM employees e LEFT JOIN companies c ON c.id = e.company_id
                WHERE e.status = 1 AND e.id IN ('.implode(',', array_fill(0, count($missing), '?')).')', $missing);
            foreach ($rows as $r) {
                $out[(int) $r['id']] = [
                    'org_id' => 0,
                    'employee_id' => (int) $r['id'],
                    'parent_id' => null,
                    'level' => 8,
                    'level_label' => self::LEVELS[8]['label'],
                    'sort_order' => 0,
                    'employee_code' => (string) $r['employee_code'],
                    'full_name' => (string) $r['full_name'],
                    'position' => (string) ($r['position'] ?? ''),
                    'department' => (string) ($r['department'] ?? ''),
                    'company_id' => $r['company_id'] !== null ? (int) $r['company_id'] : null,
                    'company_name' => (string) ($r['company_name'] ?? ''),
                    'email' => (string) ($r['email'] ?? ''),
                    'phone' => (string) ($r['phone'] ?? ''),
                    'extension' => (string) ($r['extension'] ?? ''),
                    'mobile' => (string) ($r['mobile'] ?? ''),
                    'join_date' => (string) ($r['join_date'] ?? ''),
                    'photo' => self::photoUrl($r['photo']),
                    'in_chart' => false,
                ];
            }
        }

        return $out;
    }

    /**
     * Employee ids of everyone below $employeeId (direct and indirect reportees).
     * Reads the raw table so it also sees entries the chart is not showing. Safe on looped data.
     */
    public static function descendantIds(int $employeeId): array
    {
        $children = [];
        foreach (DB::select('SELECT employee_id, parent_id FROM orgchart_structure WHERE parent_id IS NOT NULL') as $r) {
            $children[(int) $r['parent_id']][] = (int) $r['employee_id'];
        }
        $found = [];
        $stack = [$employeeId];
        while ($stack) {
            $id = array_pop($stack);
            foreach ($children[$id] ?? [] as $child) {
                if (! isset($found[$child]) && $child !== $employeeId) {
                    $found[$child] = true;
                    $stack[] = $child;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Validates a manager choice for $employeeId (0 = a new person with no reportees yet).
     * Reporting-loop protection: the manager may not be the person themselves or anyone
     * who (directly or indirectly) reports to them. Returns an error message, or null when fine.
     */
    public static function checkParent(int $employeeId, ?int $parentId): ?string
    {
        if ($parentId === null) {
            return null;
        }
        if ($parentId === $employeeId) {
            return 'A person cannot report to themselves.';
        }
        $inChart = DB::selectOne('SELECT COUNT(*) AS c FROM orgchart_structure os JOIN employees e ON e.id = os.employee_id
             WHERE os.employee_id = ? AND os.status = 1 AND e.status = 1', [$parentId]);
        if (! (int) $inChart['c']) {
            return 'The selected manager is not an active member of the org chart.';
        }
        if ($employeeId > 0 && in_array($parentId, self::descendantIds($employeeId), true)) {
            return 'That manager currently reports (directly or indirectly) to this person, which would create a loop.';
        }

        return null;
    }
}
