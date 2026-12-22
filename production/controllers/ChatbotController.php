<?php
namespace app\controllers;

use Yii;
use yii\web\Controller;

/**
 * ChatbotController — Dashboard Chatbot v4
 *
 * Architecture: one tool per dashboard panel, each running the exact same
 * queries as the live cost dashboard. No cache tables. Always live data.
 *
 * Core computation functions:
 *   computeActivityCosts()     — mirrors actionCostdashboardbatch()
 *   computeActivityResources() — mirrors actionCostdashboardactivity()
 *
 * Panel tools (direct DB → answer, no intermediate tables):
 *   get_project_costs          — project-level est vs actual
 *   get_group_costs            — cost by group
 *   get_iow_costs              — cost by IOW
 *   get_activity_costs         — cost by activity (the table)
 *   get_activity_unit_cost     — unit cost of one activity
 *   get_resource_unit_cost     — est vs actual unit cost per resource
 *   get_resource_consumption   — planned vs actual consumption per resource
 *   get_resource_cost_by_type  — cost grouped by resource type
 */
class ChatbotController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors() { return []; }

    // -----------------------------------------------------------------------
    // API key
    // -----------------------------------------------------------------------
    private function getApiKey()
    {
        $secrets = @include(Yii::getAlias('@app') . '/config/secrets.php');
        return is_array($secrets) ? ($secrets['anthropicApiKey'] ?? '') : '';
    }

    // -----------------------------------------------------------------------
    // Logging
    // -----------------------------------------------------------------------
    private static $toolLogReady = false;

    // Size log per tool call (user 2026-12-22): shows which tools send Tom the most data.
    private function logToolCall($sessionId, $toolName, $toolInput, $toolOutput, $rawChars = 0, $sentChars = 0)
    {
        try {
            $db = Yii::$app->db;
            if (!self::$toolLogReady) {
                $db->createCommand("CREATE TABLE IF NOT EXISTS chatbot_tool_logs (
                    id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NULL, session_id VARCHAR(32) NULL, tool_name VARCHAR(80) NULL,
                    tool_input TEXT NULL, tool_output MEDIUMTEXT NULL, raw_chars INT NOT NULL DEFAULT 0, sent_chars INT NOT NULL DEFAULT 0,
                    claude_reply TEXT NULL, KEY (session_id), KEY (tool_name))")->execute();
                $cols = $db->createCommand("SHOW COLUMNS FROM chatbot_tool_logs")->queryColumn();
                foreach (['created_at' => 'DATETIME NULL', 'raw_chars' => 'INT NOT NULL DEFAULT 0', 'sent_chars' => 'INT NOT NULL DEFAULT 0'] as $c => $def)
                    if (!in_array($c, $cols)) $db->createCommand("ALTER TABLE chatbot_tool_logs ADD COLUMN $c $def")->execute();
                self::$toolLogReady = true;
            }
            $db->createCommand()->insert('chatbot_tool_logs', [
                'created_at'  => date('Y-m-d H:i:s'),
                'session_id'  => $sessionId,
                'tool_name'   => $toolName,
                'tool_input'  => json_encode($toolInput,  JSON_UNESCAPED_UNICODE),
                'tool_output' => mb_substr(is_string($toolOutput) ? $toolOutput : json_encode($toolOutput, JSON_UNESCAPED_UNICODE), 0, 4000),
                'raw_chars'   => (int)$rawChars,
                'sent_chars'  => (int)$sentChars,
            ])->execute();
        } catch (\Exception $e) {}
    }

    /**
     * One tidy-up step for EVERY tool result before Tom sees it (user 2026-12-22): fewer tokens, same figures.
     * - numbers rounded by size (>=100: 2 dp, >=1: 3 dp, below 1: 4 significant digits) so small rates/consumptions survive
     * - null, empty-string and empty-array fields dropped (zeros and false KEPT - they carry meaning, e.g. no actuals)
     * - lists of 4+ records sent as {columns:[...], rows:[[...]]} (field names once, not per row)
     * - any list longer than 200 rows cut to 200 with a note (activity lists stay whole), so one huge query cannot flood the conversation
     */
    private function compactToolResult($v, $depth = 0)
    {
        if (is_float($v)) {
            if (!is_finite($v)) return null;
            $a = abs($v);
            if ($a >= 100) $r = round($v, 2); elseif ($a >= 1) $r = round($v, 3); elseif ($a == 0) $r = 0.0;
            else $r = round($v, max(0, 3 - (int)floor(log10($a))));
            return ($r == floor($r) && abs($r) < 1e15) ? (int)$r : $r;
        }
        if (!is_array($v)) return $v;
        $isList = array_keys($v) === range(0, count($v) - 1);
        $out = [];
        foreach ($v as $k => $x) {
            $x = $this->compactToolResult($x, $depth + 1);
            if (!$isList && ($x === null || $x === '' || $x === [])) continue;
            $out[$k] = $x;
        }
        if (!$isList) return $out;
        $note = null;
        if (count($out) > 200) {
            $note = 'Showing 200 of ' . count($out) . ' rows; ask a narrower question or use totals for the rest.';
            $out = array_slice($out, 0, 200);
        }
        // Table form: a list of 4+ records is sent as column names once + rows of values, instead of
        // repeating every field name on every row (the bulk of the size of the large results).
        $cols = [];
        $records = count($out) >= 4;
        foreach ($out as $row) {
            if (!is_array($row) || ($row && array_keys($row) === range(0, count($row) - 1))) { $records = false; break; }
            foreach ($row as $ck => $_) $cols[$ck] = true;
        }
        if ($records && $cols) {
            $cols = array_keys($cols);
            $rows = [];
            foreach ($out as $row) { $r = []; foreach ($cols as $ck) $r[] = array_key_exists($ck, $row) ? $row[$ck] : null; $rows[] = $r; }
            $out = ['columns' => $cols, 'rows' => $rows];
            if ($note) $out['note'] = $note;
            return $out;
        }
        return $note ? ['rows' => $out, 'note' => $note] : $out;
    }

    /**
     * Cost log per question (user 2026-12-21): tokens actually billed by Anthropic and the cost.
     * Sonnet 5.5 rates in USD per million tokens - input 2, cache write (5 min) 2.50, cache read 0.20
     * (some sources say 0.10 - kept the higher one), output 10. INR at 86 per USD.
     */
    const COST_USD_PER_MTOK = ['in' => 3.0, 'cw' => 3.75, 'cw1h' => 6.0, 'cr' => 0.30, 'out' => 15.0];   // calibrated 2026-12-22 against the Claude Console bill ($4.15 for ~4M tokens)
    const COST_INR_PER_USD  = 86;

    private $usageLogged = false;
    public $modelOverride = null;   // set only by server-side tests (model comparison 2026-12-22)
    const COST_HAIKU_USD_PER_MTOK = ['in' => 1.0, 'out' => 5.0];   // trimming step (assumed Haiku rates)

    private function logUsage($sessionId, $question, $u)
    {
        $this->usageLogged = true;
        $r = self::COST_USD_PER_MTOK; $h = self::COST_HAIKU_USD_PER_MTOK;
        $cw1h = (int)($u['cw1h'] ?? 0);
        $usd = ($u['in'] * $r['in'] + ($u['cw'] - $cw1h) * $r['cw'] + $cw1h * $r['cw1h'] + $u['cr'] * $r['cr'] + $u['out'] * $r['out']
               + ($u['h_in'] ?? 0) * $h['in'] + ($u['h_out'] ?? 0) * $h['out']) / 1e6;
        $inr = round($usd * self::COST_INR_PER_USD, 2);
        try {
            $db = Yii::$app->db;
            $db->createCommand("CREATE TABLE IF NOT EXISTS chatbot_usage_log (
                id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL, user_id INT NULL, session_id VARCHAR(32) NULL,
                question VARCHAR(500) NULL, api_calls INT NOT NULL DEFAULT 0, input_tokens INT NOT NULL DEFAULT 0,
                cache_write_tokens INT NOT NULL DEFAULT 0, cache_read_tokens INT NOT NULL DEFAULT 0, output_tokens INT NOT NULL DEFAULT 0,
                cost_usd DECIMAL(10,5) NOT NULL DEFAULT 0, cost_inr DECIMAL(10,2) NOT NULL DEFAULT 0, KEY (created_at))")->execute();
            $db->createCommand()->insert('chatbot_usage_log', [
                'created_at' => date('Y-m-d H:i:s'), 'user_id' => Yii::$app->user->isGuest ? null : (int)Yii::$app->user->id,
                'session_id' => $sessionId, 'question' => mb_substr((string)$question, 0, 500),
                'api_calls' => $u['calls'], 'input_tokens' => $u['in'], 'cache_write_tokens' => $u['cw'],
                'cache_read_tokens' => $u['cr'], 'output_tokens' => $u['out'], 'cost_usd' => round($usd, 5), 'cost_inr' => $inr,
            ])->execute();
        } catch (\Exception $e) {}
        return ['inr' => $inr, 'usd' => round($usd, 4), 'tokens' => $u];
    }

    private function updateLogReply($sessionId, $reply)
    {
        try {
            Yii::$app->db->createCommand(
                "UPDATE chatbot_tool_logs SET claude_reply = :r WHERE session_id = :s AND claude_reply IS NULL ORDER BY id DESC LIMIT 1",
                [':r' => $reply, ':s' => $sessionId]
            )->execute();
        } catch (\Exception $e) {}
    }

    // -----------------------------------------------------------------------
    // SELECT-only validator
    // -----------------------------------------------------------------------
    private function validateSelectOnly($sql)
    {
        $normalized = preg_replace('/\s+/', ' ', trim($sql));
        if (!preg_match('/^SELECT\s/i', $normalized)) {
            return 'Only SELECT queries are permitted.';
        }
        $blocked = ['INSERT','UPDATE','DELETE','DROP','TRUNCATE','ALTER','CREATE',
                    'REPLACE','CALL','EXEC','GRANT','REVOKE','LOAD','OUTFILE','DUMPFILE'];
        foreach ($blocked as $kw) {
            if (preg_match('/\b' . $kw . '\b/i', $normalized)) {
                return "Keyword '{$kw}' is not allowed in a read-only query.";
            }
        }
        return null;
    }

    // -----------------------------------------------------------------------
    // Resolve project by partial name
    // -----------------------------------------------------------------------
    /** The project the user has selected in the app (projuser_selection) - Tom's default project (user 2026-12-22). */
    private function selectedProject($db)
    {
        if (Yii::$app->user->isGuest) return null;
        $pid = (int)$db->createCommand("SELECT projectid FROM projuser_selection WHERE userid = :u LIMIT 1", [':u' => (int)Yii::$app->user->id])->queryScalar();
        if (!$pid) return null;
        return $db->createCommand("SELECT Project_Id, Name, client_name, location, project_value FROM projects WHERE Project_Id = :p", [':p' => $pid])->queryOne() ?: null;
    }

    private function resolveProject($db, $projectName)
    {
        $sel = $this->selectedProject($db);
        if (trim((string)$projectName) === '') {
            return $sel ?: ['status' => 'no_data', 'reason' => 'No project is selected in the app.'];
        }
        $row = $db->createCommand(
            "SELECT Project_Id, Name, client_name, location, project_value
             FROM projects WHERE Status = 0 AND LOWER(Name) LIKE :n LIMIT 1",
            [':n' => '%' . strtolower(trim($projectName)) . '%']
        )->queryOne();

        if (!$row) {
            // A name that matches nothing (e.g. a short form like 'Q5-Q9') means the selected project.
            return $sel ?: ['status' => 'no_data', 'reason' => "No active project found matching \"{$projectName}\"."];
        }
        return $row;
    }

    // -----------------------------------------------------------------------
    // Fuzzy activity name matcher — returns scheduleactivities rows
    // -----------------------------------------------------------------------
    private function resolveActivity($db, $pid, $activityName)
    {
        $raw    = preg_replace('/[^a-z0-9 ]/i', ' ', $activityName);
        $words  = array_values(array_filter(explode(' ', strtolower($raw)), fn($w) => strlen($w) >= 3));
        $where  = 'projectId = :pid AND status = 0';
        $params = [':pid' => $pid];

        if (!empty($words)) {
            foreach ($words as $i => $w) {
                $key = ':w' . $i;
                $where .= " AND LOWER(name) LIKE {$key}";
                $params[$key] = '%' . rtrim($w, 's') . '%';
            }
        } else {
            $where .= ' AND LOWER(name) LIKE :wfull';
            $params[':wfull'] = '%' . strtolower($activityName) . '%';
        }

        return $db->createCommand(
            "SELECT id, name, activity_id AS wan_id, quantity AS sched_qty, unit
             FROM scheduleactivities WHERE {$where} ORDER BY name LIMIT 10",
            $params
        )->queryAll();
    }

    // =======================================================================
    // CORE COMPUTATION 1 — mirrors actionCostdashboardbatch()
    // Returns array keyed by scheduleactivities.id with full per-activity costs
    // and per-resource detail captured in a single pass.
    // =======================================================================
    private function computeActivityCosts($db, $pid)
    {
        $schedActs = $db->createCommand(
            "SELECT sa.id, sa.activity_id, sa.quantity, sa.name
             FROM scheduleactivities sa WHERE sa.projectId=:pid AND sa.status=0",
            [':pid' => $pid]
        )->queryAll();

        if (empty($schedActs)) return [];

        $actIds = array_column($schedActs, 'id');
        $wbIds  = array_unique(array_filter(array_map('intval', array_column($schedActs, 'activity_id'))));

        if (empty($actIds) || empty($wbIds)) return [];

        $actIdsStr = implode(',', array_map('intval', $actIds));
        $wbIdsStr  = implode(',', $wbIds);

        // Last reported qty per schedule activity
        $lqRows = $db->createCommand(
            "SELECT activity_id, MAX(cumulated_qty) AS lq
             FROM schedule_progress_report
             WHERE activity_id IN ({$actIdsStr}) GROUP BY activity_id"
        )->queryAll();
        $lastQtyMap = [];
        foreach ($lqRows as $r) { $lastQtyMap[(int)$r['activity_id']] = (float)$r['lq']; }

        // Estimate qty per WBS id
        $penRows = $db->createCommand(
            "SELECT activity_Id, activity_qty FROM pricing_estimate_new
             WHERE activity_Id IN ({$wbIdsStr}) AND project_Id=:pid AND pricing_status=0",
            [':pid' => $pid]
        )->queryAll();
        $estQtyMap = [];
        foreach ($penRows as $r) { $estQtyMap[(int)$r['activity_Id']] = (float)$r['activity_qty']; }

        // Resources per WBS id with GRN weighted avg and store indent data
        $resRows = $db->createCommand(
            "SELECT pern.activity_id, pern.pricing_resourceid, COALESCE((SELECT CASE WHEN LOWER(rt_.Name) REGEXP 'sub.?contract' THEN 4 WHEN LOWER(rt_.Name) LIKE 'material%' OR LOWER(rt_.Name) LIKE 'investment%' THEN 2 WHEN LOWER(rt_.Name) LIKE 'consumable%' THEN 6 WHEN LOWER(rt_.Name) LIKE 'purchased input%' THEN 7 WHEN LOWER(rt_.Name) LIKE 'tool%' THEN 8 END FROM resourcetype rt_ WHERE rt_.ResourceType_Id = pern.resourcetype_Id), pern.resourcetype_Id) AS type_id,
                    pern.rate, pern.quantity AS res_qty, pern.task_ids, pern.resource_Id,
                    COALESCE(pern.display_name, r.Name, rt.Name) AS resource_name,
                    COALESCE(r.Unit, '') AS resource_unit,
                    rt.Name AS type_name,
                    grn.actual_unit_cost, grn.grn_qty, si.stock_at_site
             FROM pricing_estimate_resources_new pern
             LEFT JOIN resources r ON r.Resource_Id = pern.resource_Id
             LEFT JOIN resourcetype rt ON rt.ResourceType_Id = pern.resourcetype_Id
             LEFT JOIN (
                 SELECT por.allocation_id,
                        SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))*por.rate)
                            /NULLIF(SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))),0) AS actual_unit_cost,
                        SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))) AS grn_qty
                 FROM purchase_order_resources por
                 JOIN goods_received_note g ON g.GRN_Purchase_Order=por.order_id AND g.GRN_Item=por.resource_id
                 JOIN purchase_orders po ON po.order_id=por.order_id
                 WHERE po.project_id=:pid2 AND po.delete_status=0 AND por.delete_status=0
                 GROUP BY por.allocation_id
             ) grn ON grn.allocation_id=pern.pricing_resourceid
             LEFT JOIN (
                 SELECT si2.resource_id, si2.activity_id AS si_activity_id, si2.stock_at_site
                 FROM store_indents si2
                 INNER JOIN (
                     SELECT resource_id, activity_id, MAX(id) AS mx
                     FROM store_indents WHERE project_id=:pid3 GROUP BY resource_id, activity_id
                 ) lsi ON lsi.resource_id=si2.resource_id AND lsi.activity_id=si2.activity_id AND si2.id=lsi.mx
             ) si ON si.resource_id=pern.resource_Id AND si.si_activity_id=pern.activity_id
             WHERE pern.activity_id IN ({$wbIdsStr}) AND pern.project_id=:pid AND pern.pricing_status=0",
            [':pid' => $pid, ':pid2' => $pid, ':pid3' => $pid]
        )->queryAll();

        $resByWbs = [];
        foreach ($resRows as $r) { $resByWbs[(int)$r['activity_id']][] = $r; }

        // MB data — task amounts and work done across all sent MBs
        $taskAmountById   = [];
        $taskWorkDoneById = [];
        $mbs = $db->createCommand(
            "SELECT entries FROM wo_measurement_book
             WHERE project_id=:pid AND sent_status=1 AND delete_status=0",
            [':pid' => $pid]
        )->queryAll();
        foreach ($mbs as $mb) {
            foreach (json_decode($mb['entries'] ?? '[]', true) ?: [] as $entry) {
                foreach ($entry['tasks'] ?? [] as $task) {
                    $wd  = (float)($task['work_done'] ?? 0);
                    $rt  = (float)($task['rate']      ?? 0);
                    $tid = (int)($task['task_id']     ?? 0);
                    if ($tid) {
                        $taskAmountById[$tid]   = ($taskAmountById[$tid]   ?? 0.0) + $rt * $wd;
                        $taskWorkDoneById[$tid] = ($taskWorkDoneById[$tid] ?? 0.0) + $wd;
                    }
                }
            }
        }

        // Single pass per activity: compute rollup totals and capture per-resource detail
        $data = [];
        foreach ($schedActs as $sa) {
            $schedId   = (int)$sa['id'];
            $wbId      = (int)$sa['activity_id'];
            $schedQty  = (float)$sa['quantity'];
            $estQty    = $estQtyMap[$wbId] ?? 0;
            $lastQty   = $lastQtyMap[$schedId] ?? 0;
            $resources = $resByWbs[$wbId] ?? [];
            $ratio     = ($schedQty > 0) ? $estQty / $schedQty : 0.0;

            $unitCost    = 0.0;
            $actualTotal = 0.0;
            $resDetail   = [];

            foreach ($resources as $r) {
                $typeId             = (int)$r['type_id'];
                $resQty             = (float)$r['res_qty'];
                $estRate            = (float)$r['rate'];
                $plannedConsumption = round($resQty * $ratio, 3);

                $unitCost += $resQty * $estRate;

                $indentRaised = false;
                $hasMb        = false;

                if ($typeId === 4) {
                    $taskIds = array_filter(array_map('intval', explode(',', $r['task_ids'] ?? '')));
                    $wdVal = 0.0; $wdQty = 0.0;
                    foreach ($taskIds as $tid) {
                        $wdVal += $taskAmountById[$tid]   ?? 0.0;
                        $wdQty += $taskWorkDoneById[$tid] ?? 0.0;
                    }
                    $actUnit           = $wdQty > 0 ? $wdVal / $wdQty : null;
                    $hasMb             = $wdQty > 0;
                    $actualConsumption = ($lastQty > 0 && $wdQty > 0)
                        ? round($wdQty / $lastQty, 3) : $plannedConsumption;
                } elseif (in_array($typeId, [2, 6, 7, 8])) {
                    $actUnit      = ($r['actual_unit_cost'] !== null) ? (float)$r['actual_unit_cost'] : null;
                    $indentRaised = ($r['stock_at_site'] !== null);
                    if ($indentRaised && $lastQty > 0) {
                        $actualConsumption = round(
                            max(0, (float)($r['grn_qty'] ?? 0) - (float)($r['stock_at_site'] ?? 0)) / $lastQty,
                            3
                        );
                    } else {
                        $actualConsumption = $plannedConsumption;
                    }
                } else {
                    $actUnit           = null;
                    $actualConsumption = $plannedConsumption;
                }

                // Mirrors live dashboard: only include resource in actualTotal when actUnit !== null
                // (GRN price exists for materials, MB entry exists for SC). No est-fallback.
                $effectiveActUnit = $actUnit !== null ? $actUnit : $estRate;
                $hasActual = ($actUnit !== null);

                if ($hasActual) {
                    $actualTotal += $actUnit * $actualConsumption;
                }

                $resName = $r['resource_name'] ?? '';
                if ($resName === '') continue;

                $resDetail[] = [
                    'resource_name'       => $resName,
                    'resource_unit'       => $r['resource_unit'] ?? '',
                    'resource_type_name'  => $r['type_name'] ?? '',
                    'qty_per_unit'        => $resQty,
                    'est_unit_cost'       => $estRate,
                    'act_unit_cost'       => $actUnit,
                    'effective_act_unit'  => $effectiveActUnit,
                    'planned_consumption' => $plannedConsumption,
                    'actual_consumption'  => $actualConsumption,
                    'indent_raised'       => $indentRaised,
                    'has_mb'              => $hasMb,
                    'has_actual'          => $hasActual,
                    'est_cost'            => round($estRate * $plannedConsumption, 4),
                    'act_cost'            => round($actUnit !== null ? $actUnit * $actualConsumption : 0, 4),
                ];
            }

            $estUCTotal  = $unitCost * $ratio;
            $hasAnyActual = $actualTotal > 0;

            // Mirrors live dashboard: acoa = actualTotal × schedQty; actwd gated on actualTotal > 0
            $acoa  = round($actualTotal * $schedQty, 2);
            $estwd = round($estUCTotal * $lastQty, 2);
            $actwd = $hasAnyActual ? round($actualTotal * $lastQty, 2) : $estwd;

            $data[$schedId] = [
                'wbId'       => $wbId,
                'name'       => $sa['name'],
                'schedQty'   => $schedQty,
                'estQty'     => $estQty,
                'lastQty'    => $lastQty,
                'unitCost'   => round($unitCost,    4),
                'estUCTotal' => round($estUCTotal,  4),
                'est'        => round($unitCost * $estQty, 2),
                'acoa'       => $acoa,
                'estwd'      => $estwd,
                'actwd'      => $actwd,
                'has_actual' => $hasAnyActual,
                'resources'  => $resDetail,
            ];
        }
        return $data;
    }

    // =======================================================================
    // CORE COMPUTATION 2 — mirrors actionCostdashboardactivity()
    // Per-activity resource detail for a single schedule activity.
    // Used by resource unit cost, consumption, and cost-by-type tools.
    // =======================================================================
    private function computeActivityResources($db, $pid, $schedId, $wbId, $schedQty)
    {
        // Estimate qty
        $estQty = (float)($db->createCommand(
            "SELECT COALESCE(activity_qty,0) FROM pricing_estimate_new
             WHERE activity_Id=:wid AND project_Id=:pid AND pricing_status=0 LIMIT 1",
            [':wid' => $wbId, ':pid' => $pid]
        )->queryScalar() ?: 0);

        // Last reported qty — matches actionCostdashboardactivity: ORDER BY updated_at DESC LIMIT 1
        $lastQty = (float)($db->createCommand(
            "SELECT COALESCE(cumulated_qty,0) FROM schedule_progress_report
             WHERE activity_id=:sid ORDER BY updated_at DESC LIMIT 1",
            [':sid' => $schedId]
        )->queryScalar() ?: 0);

        $ratio = ($schedQty > 0) ? $estQty / $schedQty : 0.0;

        // Resources with GRN weighted avg and store indent
        $rows = $db->createCommand(
            "SELECT pern.pricing_resourceid,
                    COALESCE(pern.display_name, r.Name, rt.Name) AS resource_name,
                    COALESCE(rt.Name, '') AS type_name,
                    pern.rate, pern.quantity AS res_qty,
                    COALESCE((SELECT CASE WHEN LOWER(rt_.Name) REGEXP 'sub.?contract' THEN 4 WHEN LOWER(rt_.Name) LIKE 'material%' OR LOWER(rt_.Name) LIKE 'investment%' THEN 2 WHEN LOWER(rt_.Name) LIKE 'consumable%' THEN 6 WHEN LOWER(rt_.Name) LIKE 'purchased input%' THEN 7 WHEN LOWER(rt_.Name) LIKE 'tool%' THEN 8 END FROM resourcetype rt_ WHERE rt_.ResourceType_Id = pern.resourcetype_Id), pern.resourcetype_Id) AS type_id,
                    COALESCE(r.Unit, '') AS unit,
                    grn_cost.actual_unit_cost, grn_cost.grn_qty,
                    si.stock_at_site, pern.task_ids
             FROM pricing_estimate_resources_new pern
             LEFT JOIN resources r     ON r.Resource_Id      = pern.resource_Id
             LEFT JOIN resourcetype rt ON rt.ResourceType_Id = pern.resourcetype_Id
             LEFT JOIN (
                 SELECT por.allocation_id,
                        SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4)) * por.rate)
                            / NULLIF(SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))), 0) AS actual_unit_cost,
                        SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))) AS grn_qty
                 FROM purchase_order_resources por
                 JOIN goods_received_note g ON g.GRN_Purchase_Order=por.order_id AND g.GRN_Item=por.resource_id
                 JOIN purchase_orders po    ON po.order_id=por.order_id
                 WHERE po.project_id=:pid2 AND po.delete_status=0 AND por.delete_status=0
                 GROUP BY por.allocation_id
             ) grn_cost ON grn_cost.allocation_id=pern.pricing_resourceid
             LEFT JOIN (
                 SELECT si2.resource_id, si2.stock_at_site
                 FROM store_indents si2
                 INNER JOIN (
                     SELECT resource_id, MAX(id) AS max_id
                     FROM store_indents WHERE project_id=:pid3 AND activity_id=:wid2
                     GROUP BY resource_id
                 ) latest ON latest.resource_id=si2.resource_id AND si2.id=latest.max_id
             ) si ON si.resource_id=pern.resource_Id
             WHERE pern.activity_id=:wid AND pern.project_id=:pid AND pern.pricing_status=0
             ORDER BY pern.rate DESC",
            [':wid' => $wbId, ':pid' => $pid, ':pid2' => $pid, ':pid3' => $pid, ':wid2' => $wbId]
        )->queryAll();

        if (empty($rows)) return [];

        // MB data scoped to this activity's wbId
        $taskWorkDoneById = [];
        $taskAmountById   = [];
        $allMbs = $db->createCommand(
            "SELECT entries FROM wo_measurement_book
             WHERE project_id=:pid AND sent_status=1 AND delete_status=0",
            [':pid' => $pid]
        )->queryAll();
        foreach ($allMbs as $mb) {
            foreach (json_decode($mb['entries'] ?? '[]', true) ?: [] as $entry) {
                if ((int)($entry['activity_id'] ?? 0) !== $wbId) continue;
                foreach ($entry['tasks'] ?? [] as $task) {
                    $wd  = (float)($task['work_done'] ?? 0);
                    $rt  = (float)($task['rate']      ?? 0);
                    $tid = (int)($task['task_id']     ?? 0);
                    if ($tid) {
                        $taskWorkDoneById[$tid] = ($taskWorkDoneById[$tid] ?? 0.0) + $wd;
                        $taskAmountById[$tid]   = ($taskAmountById[$tid]   ?? 0.0) + $rt * $wd;
                    }
                }
            }
        }

        $items = [];
        foreach ($rows as $r) {
            $resQty             = (float)$r['res_qty'];
            $typeId             = (int)$r['type_id'];
            $estRate            = (float)$r['rate'];
            // Round to 3 — matches actionCostdashboardactivity
            $plannedConsumption = round($resQty * $ratio, 3);

            $indentRaised = false;
            $hasMb        = false;

            if ($typeId === 4) {
                $taskIds = array_filter(array_map('intval', explode(',', $r['task_ids'] ?? '')));
                $wdVal = 0.0; $wdQty = 0.0;
                foreach ($taskIds as $tid) {
                    $wdVal += $taskAmountById[$tid]   ?? 0.0;
                    $wdQty += $taskWorkDoneById[$tid] ?? 0.0;
                }
                $actUnit           = $wdQty > 0 ? $wdVal / $wdQty : null;
                $hasMb             = $wdQty > 0;
                $actualConsumption = ($lastQty > 0 && $wdQty > 0)
                    ? round($wdQty / $lastQty, 3) : $plannedConsumption;
            } elseif (in_array($typeId, [2, 6, 7, 8])) {
                $actUnit      = ($r['actual_unit_cost'] !== null) ? (float)$r['actual_unit_cost'] : null;
                $indentRaised = ($r['stock_at_site'] !== null);
                if ($indentRaised && $lastQty > 0) {
                    $actualConsumption = round(
                        max(0, (float)($r['grn_qty'] ?? 0) - (float)($r['stock_at_site'] ?? 0)) / $lastQty,
                        3
                    );
                } else {
                    $actualConsumption = $plannedConsumption;
                }
            } else {
                $actUnit           = null;
                $actualConsumption = $plannedConsumption;
            }

            // has_actual mirrors JS: (isMaterial && indent_raised) || (isSC && has_mb)
            $hasActual = ($indentRaised && in_array($typeId, [2, 6, 7, 8])) || ($hasMb && $typeId === 4);

            // For cost totals, dashboard falls back to estimated when no actual (actUC = hasAct ? actual : est)
            $effectiveActUnit = $actUnit !== null ? $actUnit : $estRate;

            $items[] = [
                'resource_name'       => $r['resource_name'],
                'resource_type'       => $r['type_name'],
                'unit'                => $r['unit'],
                'qty_per_unit'        => $resQty,
                'est_unit_cost'       => $estRate,
                'act_unit_cost'       => $actUnit,
                'effective_act_unit'  => $effectiveActUnit,
                'planned_consumption' => $plannedConsumption,
                'actual_consumption'  => $actualConsumption,
                'indent_raised'       => $indentRaised,
                'has_mb'              => $hasMb,
                'has_actual'          => $hasActual,
                'est_cost'            => round($estRate * $plannedConsumption, 4),
                // act_cost uses dashboard fallback: effectiveActUnit × actualConsumption
                'act_cost'            => round($effectiveActUnit * $actualConsumption, 4),
            ];
        }

        return [
            'last_qty' => $lastQty,
            'est_qty'  => $estQty,
            'items'    => $items,
        ];
    }

    // =======================================================================
    // PANEL TOOLS — one per dashboard panel
    // =======================================================================

    // ── Tool 1: Project-level cost summary ──────────────────────────────────
    private function toolGetProjectCosts($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid     = (int)$project['Project_Id'];
        $actData = $this->computeActivityCosts($db, $pid);

        if (empty($actData)) {
            return ['status' => 'no_data', 'reason' => "No cost data found for \"{$project['Name']}\"."];
        }

        // Dashboard JS: totAcoa += acoa > 0 ? acoa : est
        // Since acoa now uses est fallback, acoa always >= est when no actuals (= est)
        // Use has_actual flag to decide which to show, matching JS hasReal logic
        $totEst = 0.0; $totAcoa = 0.0; $totEstWD = 0.0; $totActWD = 0.0; $hasAnyActual = false;
        foreach ($actData as $c) {
            $totEst   += $c['est'];
            $totEstWD += $c['estwd'];
            // acoa already = est when no actuals (fallback in computeActivityCosts)
            $totAcoa  += $c['acoa'];
            $totActWD += $c['actwd'];
            if ($c['has_actual']) $hasAnyActual = true;
        }

        return [
            'status'          => 'ok',
            'project'         => $project['Name'],
            'client'          => $project['client_name'],
            'location'        => $project['location'],
            'contract_value'  => (float)$project['project_value'],
            'estimated_cost'  => round($totEst,   2),
            'actual_cost'     => $hasAnyActual ? round($totAcoa, 2) : null,
            'has_actual'      => $hasAnyActual,
            'difference'      => $hasAnyActual ? round($totEst - $totAcoa, 2) : null,
            'ecwd'            => round($totEstWD, 2),
            'acwd'            => round($totActWD, 2),
            'ecwd_acwd_diff'  => round($totEstWD - $totActWD, 2),
            'as_of'           => date('Y-m-d H:i:s'),
        ];
    }

    // ── Tool 2: Cost by Group ────────────────────────────────────────────────
    private function toolGetGroupCosts($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid     = (int)$project['Project_Id'];
        $actData = $this->computeActivityCosts($db, $pid);

        if (empty($actData)) {
            return ['status' => 'no_data', 'reason' => "No cost data found for \"{$project['Name']}\"."];
        }

        // Build hierarchy maps. Fixed 2026-12-21: activities carry their IOW group directly
        // (workgroup_activities_new.iow_group_id); the old workgroups_new join used columns that do not exist.
        $groupRows = $db->createCommand(
            "SELECT DISTINCT ig.id AS group_id, ig.name AS group_name
             FROM workgroup_activities_new wan JOIN iow_groups ig ON ig.id=wan.iow_group_id
             WHERE wan.project_Id=:pid AND wan.pricing_status=0 ORDER BY ig.name",
            [':pid' => $pid]
        )->queryAll();
        $groupNames = [];
        foreach ($groupRows as $r) { $groupNames[(int)$r['group_id']] = $r['group_name']; }

        $schedWan = $db->createCommand(
            "SELECT id AS sched_id, activity_id AS wan_id FROM scheduleactivities WHERE projectId=:pid AND status=0",
            [':pid' => $pid]
        )->queryAll();
        $schedToWan = [];
        foreach ($schedWan as $r) { $schedToWan[(int)$r['sched_id']] = (int)$r['wan_id']; }

        $wanGrpRows = $db->createCommand(
            "SELECT id AS wan_id, iow_group_id AS group_id FROM workgroup_activities_new WHERE project_Id=:pid AND pricing_status=0",
            [':pid' => $pid]
        )->queryAll();
        $wanIowMap = []; $iowToGroup = [];
        foreach ($wanGrpRows as $r) { $wanIowMap[(int)$r['wan_id']] = (int)$r['group_id']; $iowToGroup[(int)$r['group_id']] = (int)$r['group_id']; }

        $grpAgg = [];
        foreach ($actData as $schedId => $c) {
            $wanId = $schedToWan[$schedId] ?? null;
            if (!$wanId) continue;
            $iowId = $wanIowMap[$wanId] ?? null;
            if (!$iowId) continue;
            $gid = $iowToGroup[$iowId] ?? null;
            if (!$gid) continue;
            if (!isset($grpAgg[$gid])) {
                $grpAgg[$gid] = ['est' => 0.0, 'acoa' => 0.0, 'estwd' => 0.0, 'actwd' => 0.0, 'has_actual' => false];
            }
            $grpAgg[$gid]['est']   += $c['est'];
            $grpAgg[$gid]['estwd'] += $c['estwd'];
            // acoa already uses est fallback when no actuals
            $grpAgg[$gid]['acoa']  += $c['acoa'];
            $grpAgg[$gid]['actwd'] += $c['actwd'];
            if ($c['has_actual']) $grpAgg[$gid]['has_actual'] = true;
        }

        $filter = strtolower(trim($input['group_name'] ?? ''));
        $result = [];
        foreach ($groupRows as $g) {
            $gid  = (int)$g['group_id'];
            $name = $g['group_name'];
            if ($filter !== '' && strpos(strtolower($name), $filter) === false) continue;
            $agg  = $grpAgg[$gid] ?? ['est' => 0, 'acoa' => 0, 'estwd' => 0, 'actwd' => 0, 'has_actual' => false];
            $result[] = [
                'group_name'     => $name,
                'has_actual'     => $agg['has_actual'],
                'estimated_cost' => round($agg['est'],  2),
                'actual_cost'    => $agg['has_actual'] ? round($agg['acoa'], 2) : null,
                'difference'     => $agg['has_actual'] ? round($agg['est'] - $agg['acoa'], 2) : null,
                'ecwd'           => round($agg['estwd'], 2),
                'acwd'           => round($agg['actwd'], 2),
                'ecwd_acwd_diff' => round($agg['estwd'] - $agg['actwd'], 2),
            ];
        }

        if (empty($result)) {
            return ['status' => 'no_data', 'reason' => "No groups found" . ($filter ? " matching \"{$filter}\"" : '') . "."];
        }

        return [
            'status'  => 'ok',
            'project' => $project['Name'],
            'as_of'   => date('Y-m-d H:i:s'),
            'groups'  => $result,
        ];
    }

    // ── Tool 3: Cost by IOW ──────────────────────────────────────────────────
    private function toolGetIowCosts($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid     = (int)$project['Project_Id'];
        $actData = $this->computeActivityCosts($db, $pid);

        if (empty($actData)) {
            return ['status' => 'no_data', 'reason' => "No cost data found for \"{$project['Name']}\"."];
        }

        $iowRows = $db->createCommand(
            "SELECT wg.Workgroup_Id AS iow_id, wg.Name AS iow_name, wg.iowGroupid AS group_id,
                    ig.name AS group_name
             FROM workgroups_new wg JOIN iow_groups ig ON ig.id=wg.iowGroupid
             WHERE wg.Project_Id=:pid AND wg.pricing_status=0 ORDER BY ig.name, wg.Name",
            [':pid' => $pid]
        )->queryAll();

        $wanToIow = $db->createCommand(
            "SELECT wan.id AS wan_id, wg.Workgroup_Id AS iow_id FROM workgroup_activities_new wan
             JOIN workgroups_new wg ON wg.Workgroup_Id=wan.wbs_id AND wg.Project_Id=:pid
             WHERE wan.project_Id=:pid2 AND wan.pricing_status=0",
            [':pid' => $pid, ':pid2' => $pid]
        )->queryAll();
        $wanIowMap = [];
        foreach ($wanToIow as $r) { $wanIowMap[(int)$r['wan_id']] = (int)$r['iow_id']; }

        $schedWan = $db->createCommand(
            "SELECT id AS sched_id, activity_id AS wan_id FROM scheduleactivities WHERE projectId=:pid AND status=0",
            [':pid' => $pid]
        )->queryAll();
        $schedToWan = [];
        foreach ($schedWan as $r) { $schedToWan[(int)$r['sched_id']] = (int)$r['wan_id']; }

        $iowAgg = [];
        foreach ($actData as $schedId => $c) {
            $wanId = $schedToWan[$schedId] ?? null;
            if (!$wanId) continue;
            $iowId = $wanIowMap[$wanId] ?? null;
            if (!$iowId) continue;
            if (!isset($iowAgg[$iowId])) {
                $iowAgg[$iowId] = ['est' => 0.0, 'acoa' => 0.0, 'estwd' => 0.0, 'actwd' => 0.0, 'has_actual' => false];
            }
            $iowAgg[$iowId]['est']   += $c['est'];
            $iowAgg[$iowId]['estwd'] += $c['estwd'];
            $iowAgg[$iowId]['acoa']  += $c['acoa'];
            $iowAgg[$iowId]['actwd'] += $c['actwd'];
            if ($c['has_actual']) $iowAgg[$iowId]['has_actual'] = true;
        }

        $filter = strtolower(trim($input['iow_name'] ?? ''));
        $result = [];
        foreach ($iowRows as $iow) {
            $iid  = (int)$iow['iow_id'];
            $name = $iow['iow_name'];
            if ($filter !== '' && strpos(strtolower($name), $filter) === false) continue;
            $agg  = $iowAgg[$iid] ?? ['est' => 0, 'acoa' => 0, 'estwd' => 0, 'actwd' => 0, 'has_actual' => false];
            $result[] = [
                'iow_name'       => $name,
                'group_name'     => $iow['group_name'],
                'has_actual'     => $agg['has_actual'],
                'estimated_cost' => round($agg['est'],  2),
                'actual_cost'    => $agg['has_actual'] ? round($agg['acoa'], 2) : null,
                'difference'     => $agg['has_actual'] ? round($agg['est'] - $agg['acoa'], 2) : null,
                'ecwd'           => round($agg['estwd'], 2),
                'acwd'           => round($agg['actwd'], 2),
                'ecwd_acwd_diff' => round($agg['estwd'] - $agg['actwd'], 2),
            ];
        }

        if (empty($result)) {
            return ['status' => 'no_data', 'reason' => "No IOW items found" . ($filter ? " matching \"{$filter}\"" : '') . "."];
        }

        return [
            'status'  => 'ok',
            'project' => $project['Name'],
            'as_of'   => date('Y-m-d H:i:s'),
            'iow_items' => $result,
        ];
    }

    // ── Tool 4: Cost by Activity (the full table) ────────────────────────────
    private function toolGetActivityCosts($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid     = (int)$project['Project_Id'];
        $actData = $this->computeActivityCosts($db, $pid);

        if (empty($actData)) {
            return ['status' => 'no_data', 'reason' => "No activity cost data found for \"{$project['Name']}\"."];
        }

        $filter = strtolower(trim($input['activity_name'] ?? ''));

        $rows = [];
        foreach ($actData as $schedId => $c) {
            if ($filter !== '' && strpos(strtolower($c['name']), $filter) === false) continue;
            $rows[] = [
                'activity_name'          => $c['name'],
                'estimated_unit_cost'    => $c['estUCTotal'],
                'quantity_of_work_done'  => $c['lastQty'],
                'estimated_cost'         => $c['est'],
                'actual_cost'            => $c['has_actual'] ? $c['acoa'] : null,
                'difference'             => $c['has_actual'] ? round($c['est'] - $c['acoa'], 2) : null,
                'has_actual'             => $c['has_actual'],
                'ecwd'                   => $c['estwd'],
                'acwd'                   => $c['has_actual'] ? $c['actwd'] : null,
            ];
        }

        if (empty($rows)) {
            return ['status' => 'no_data', 'reason' => "No activities found" . ($filter ? " matching \"{$filter}\"" : '') . "."];
        }

        return [
            'status'     => 'ok',
            'project'    => $project['Name'],
            'as_of'      => date('Y-m-d H:i:s'),
            'count'      => count($rows),
            'activities' => $rows,
        ];
    }

    // ── Tool 5: Unit cost of a single activity ───────────────────────────────
    private function toolGetActivityUnitCost($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $activityName = trim($input['activity_name'] ?? '');

        if ($activityName === '') {
            return ['status' => 'no_data', 'reason' => 'activity_name is required.'];
        }

        $matches = $this->resolveActivity($db, $pid, $activityName);

        if (empty($matches)) {
            return ['status' => 'no_data', 'reason' => "No activity matching \"{$activityName}\" found in \"{$project['Name']}\"."];
        }
        if (count($matches) > 1) {
            return [
                'status'     => 'ambiguous',
                'reason'     => 'Multiple activities matched. Ask the user to clarify.',
                'candidates' => array_column($matches, 'name'),
            ];
        }

        $act     = $matches[0];
        $schedId = (int)$act['id'];
        $wbId    = (int)$act['wan_id'];

        $res = $this->computeActivityResources($db, $pid, $schedId, $wbId, (float)$act['sched_qty']);
        if (empty($res)) {
            return ['status' => 'no_data', 'reason' => "No resource data found for \"{$act['name']}\"."];
        }

        // Unit cost of activity = sum of (rate × planned_consumption) across all resources
        // mirrors renderCdUnitCostOfActivity() in _performancedashboard.js:
        //   estUC * estCons for estimated
        //   actUC = hasAct ? actual_unit_cost : estUC (fallback) for actual
        $estUCA = 0.0; $actUCA = 0.0; $hasActual = false;
        foreach ($res['items'] as $r) {
            $estUCA += $r['est_unit_cost'] * $r['planned_consumption'];
            // effective_act_unit already applies dashboard fallback (est when no actual)
            $actUCA += $r['effective_act_unit'] * $r['actual_consumption'];
            if ($r['has_actual']) $hasActual = true;
        }

        return [
            'status'                  => 'ok',
            'project'                 => $project['Name'],
            'activity'                => $act['name'],
            'unit'                    => $act['unit'],
            'schedule_qty'            => (float)$act['sched_qty'],
            'qty_done'                => $res['last_qty'],
            'estimated_unit_cost'     => round($estUCA, 4),
            'actual_unit_cost'        => $hasActual ? round($actUCA, 4) : null,
            'has_actual'              => $hasActual,
            'as_of'                   => date('Y-m-d H:i:s'),
        ];
    }

    // ── Tool 6: Unit cost of resource (est vs actual) ────────────────────────
    private function toolGetResourceUnitCost($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $activityName = trim($input['activity_name'] ?? '');
        $resourceName = strtolower(trim($input['resource_name'] ?? ''));

        if ($activityName === '') {
            return ['status' => 'no_data', 'reason' => 'activity_name is required for resource unit cost.'];
        }

        $matches = $this->resolveActivity($db, $pid, $activityName);
        if (empty($matches)) {
            return ['status' => 'no_data', 'reason' => "No activity matching \"{$activityName}\" found in \"{$project['Name']}\"."];
        }
        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'reason' => 'Multiple activities matched.', 'candidates' => array_column($matches, 'name')];
        }

        $act = $matches[0];
        $res = $this->computeActivityResources($db, $pid, (int)$act['id'], (int)$act['wan_id'], (float)$act['sched_qty']);
        if (empty($res)) {
            return ['status' => 'no_data', 'reason' => "No resource data found for \"{$act['name']}\"."];
        }

        $items = $res['items'];
        if ($resourceName !== '') {
            $items = array_values(array_filter($items, fn($r) => strpos(strtolower($r['resource_name']), $resourceName) !== false));
        }
        if (empty($items)) {
            return ['status' => 'no_data', 'reason' => "No resource matching \"{$resourceName}\" found in activity \"{$act['name']}\"."];
        }

        return [
            'status'    => 'ok',
            'project'   => $project['Name'],
            'activity'  => $act['name'],
            'unit'      => $act['unit'],
            'as_of'     => date('Y-m-d H:i:s'),
            'resources' => array_map(fn($r) => [
                'resource_name'   => $r['resource_name'],
                'resource_type'   => $r['resource_type'],
                'unit'            => $r['unit'],
                'est_unit_cost'   => $r['est_unit_cost'],
                'act_unit_cost'   => $r['act_unit_cost'],
                // has_actual: material needs indent raised, SC needs MB entry (mirrors JS dashboard)
                'has_actual'      => $r['has_actual'],
            ], $items),
        ];
    }

    // ── Tool 7: Resource consumption (planned vs actual) ─────────────────────
    private function toolGetResourceConsumption($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $activityName = trim($input['activity_name'] ?? '');
        $resourceName = strtolower(trim($input['resource_name'] ?? ''));

        if ($activityName === '') {
            return ['status' => 'no_data', 'reason' => 'activity_name is required for resource consumption.'];
        }

        $matches = $this->resolveActivity($db, $pid, $activityName);
        if (empty($matches)) {
            return ['status' => 'no_data', 'reason' => "No activity matching \"{$activityName}\" found in \"{$project['Name']}\"."];
        }
        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'reason' => 'Multiple activities matched.', 'candidates' => array_column($matches, 'name')];
        }

        $act = $matches[0];
        $res = $this->computeActivityResources($db, $pid, (int)$act['id'], (int)$act['wan_id'], (float)$act['sched_qty']);
        if (empty($res)) {
            return ['status' => 'no_data', 'reason' => "No resource data found for \"{$act['name']}\"."];
        }

        $items = $res['items'];
        if ($resourceName !== '') {
            $items = array_values(array_filter($items, fn($r) => strpos(strtolower($r['resource_name']), $resourceName) !== false));
        }
        if (empty($items)) {
            return ['status' => 'no_data', 'reason' => "No resource matching \"{$resourceName}\" found in activity \"{$act['name']}\"."];
        }

        return [
            'status'    => 'ok',
            'project'   => $project['Name'],
            'activity'  => $act['name'],
            'unit'      => $act['unit'],
            'qty_done'  => $res['last_qty'],
            'as_of'     => date('Y-m-d H:i:s'),
            'resources' => array_map(fn($r) => [
                'resource_name'       => $r['resource_name'],
                'resource_type'       => $r['resource_type'],
                'unit'                => $r['unit'],
                'planned_consumption' => $r['planned_consumption'],
                // Dashboard shows actual_consumption only when indent_raised (material) or has_mb (SC)
                'actual_consumption'  => $r['has_actual'] ? $r['actual_consumption'] : $r['planned_consumption'],
                'has_actual'          => $r['has_actual'],
            ], $items),
        ];
    }

    // ── Tool 8: Resource cost by type (Material / Labour / Plant / SC) ───────
    private function toolGetResourceCostByType($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $activityName = trim($input['activity_name'] ?? '');

        if ($activityName === '') {
            return ['status' => 'no_data', 'reason' => 'activity_name is required for resource cost by type.'];
        }

        $matches = $this->resolveActivity($db, $pid, $activityName);
        if (empty($matches)) {
            return ['status' => 'no_data', 'reason' => "No activity matching \"{$activityName}\" found in \"{$project['Name']}\"."];
        }
        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'reason' => 'Multiple activities matched.', 'candidates' => array_column($matches, 'name')];
        }

        $act = $matches[0];
        $res = $this->computeActivityResources($db, $pid, (int)$act['id'], (int)$act['wan_id'], (float)$act['sched_qty']);
        if (empty($res)) {
            return ['status' => 'no_data', 'reason' => "No resource data found for \"{$act['name']}\"."];
        }

        // Group by resource_type — mirrors renderCdResourceCost() in JS dashboard:
        //   actUC = hasActual ? actual_unit_cost : estUC  (fallback to est when no actual)
        //   groups[key].act += actUC * actCons  (always, for ALL rows)
        $byType = [];
        foreach ($res['items'] as $r) {
            $tn = $r['resource_type'] ?: 'Other';
            if (!isset($byType[$tn])) {
                $byType[$tn] = ['est_cost' => 0.0, 'act_cost' => 0.0, 'has_actual' => false];
            }
            $byType[$tn]['est_cost'] += $r['est_cost'];
            // act_cost already uses effectiveActUnit (dashboard fallback), always add it
            $byType[$tn]['act_cost'] += $r['act_cost'];
            if ($r['has_actual']) $byType[$tn]['has_actual'] = true;
        }

        $result = [];
        foreach ($byType as $tn => $vals) {
            $result[] = [
                'resource_type' => $tn,
                'estimated_cost'=> round($vals['est_cost'], 2),
                'actual_cost'   => $vals['has_actual'] ? round($vals['act_cost'], 2) : null,
                'has_actual'    => $vals['has_actual'],
            ];
        }

        return [
            'status'         => 'ok',
            'project'        => $project['Name'],
            'activity'       => $act['name'],
            'as_of'          => date('Y-m-d H:i:s'),
            'by_resource_type' => $result,
        ];
    }

    // =======================================================================
    // SUPPORTING TOOLS (unchanged logic, no cache dependency)
    // =======================================================================

    private function toolGetProjects($db)
    {
        $rows = $db->createCommand(
            "SELECT Project_Id, Name, client_name, location, start_date, end_date, project_value
             FROM projects WHERE Status=0 ORDER BY Name ASC LIMIT 50"
        )->queryAll();

        if (empty($rows)) return ['status' => 'no_data', 'reason' => 'No active projects found.'];

        return [
            'status'   => 'ok',
            'count'    => count($rows),
            'projects' => array_map(fn($p) => [
                'name'           => $p['Name'],
                'client'         => $p['client_name'],
                'location'       => $p['location'],
                'start_date'     => $p['start_date'],
                'end_date'       => $p['end_date'],
                'contract_value' => (float)$p['project_value'],
            ], $rows),
        ];
    }

    private function toolGetActivityKpi($db, $input)
    {
        $activityName = trim($input['activity_name'] ?? '');
        $projectName  = trim($input['project_name']  ?? '');

        if ($activityName === '') return ['status' => 'no_data', 'reason' => 'activity_name is required.'];

        $where  = "sa.status=0";
        $params = [];
        if ($projectName !== '') {
            $where .= " AND LOWER(p.Name) LIKE :pname";
            $params[':pname'] = '%' . strtolower($projectName) . '%';
        }
        $raw   = preg_replace('/[^a-z0-9 ]/i', ' ', $activityName);
        $words = array_values(array_filter(explode(' ', $raw), fn($w) => strlen($w) >= 4));
        foreach ($words as $i => $word) {
            $key = ':aw' . $i;
            $where .= " AND LOWER(sa.name) LIKE {$key}";
            $params[$key] = '%' . strtolower(rtrim($word, 's')) . '%';
        }

        $acts = $db->createCommand(
            "SELECT sa.id, sa.name, sa.duration, sa.old_duration, sa.unit,
                    sa.quantity, sa.completed_status, sa.start_date,
                    sa.actual_start_date, sa.actual_end_date, sa.end_date,
                    sa.resource_units, sa.critical_status,
                    sa.projectId AS pid, p.Name AS project_name
             FROM scheduleactivities sa
             JOIN projects p ON p.Project_Id=sa.projectId AND p.Status=0
             WHERE {$where} ORDER BY sa.start_date DESC LIMIT 5",
            $params
        )->queryAll();

        if (empty($acts)) return ['status' => 'no_data', 'reason' => "No activity found matching \"{$activityName}\"."];
        if (count($acts) > 1) {
            return [
                'status'     => 'ambiguous',
                'reason'     => 'Multiple activities matched. Ask the user to specify which one.',
                'candidates' => array_map(fn($a) => ['name' => $a['name'], 'project' => $a['project_name']], $acts),
            ];
        }

        $act   = $acts[0];
        $actid = (int)$act['id'];
        $pid   = (int)$act['pid'];

        // Exact port of _buildKpi() from ProjectsmainController.php
        $san = $db->createCommand(
            "SELECT progress, cycle_qty, Workhours, Cycles, Resourceunits, cycle_unit_type
             FROM schedule_activity_new WHERE actvity_id=$actid"
        )->queryOne();

        $target_qty     = (float)($act['quantity'] ?? 0);
        $unit           = $act['unit'] ?? '';
        $wh             = $san ? (int)$san['Workhours']  : 8;
        $progress       = $san ? (float)$san['progress'] : 0;
        $resource_units = max(1, (float)($act['resource_units'] ?? 1));

        $pr = $db->createCommand(
            "SELECT cumulated_qty FROM schedule_progress_report
             WHERE activity_id=$actid ORDER BY updated_at DESC LIMIT 1"
        )->queryOne();
        $actual_qty    = $pr ? (float)$pr['cumulated_qty'] : 0;
        $work_done_pct = ($target_qty > 0) ? round($actual_qty / $target_qty * 100, 1) : $progress;

        $duration   = (float)($act['duration']     ?? 0);
        $b_duration = (float)($act['old_duration'] ?? 0);

        $target_cycle = ($target_qty > 0)
            ? round(($b_duration / $target_qty) * $wh, 3) : 0;
        $actual_cycle = 0;
        $actual_prod  = 0;

        $brk = $db->createCommand(
            "SELECT SUM(break_hour) AS total_break FROM schedule_progress_report_log
             WHERE activity_id=$actid"
        )->queryOne();
        $cum_break = $brk ? (float)$brk['total_break'] : 0;
        $cap_max   = 0;
        $cap_used  = 0;

        $cod_rows = $db->createCommand(
            "SELECT cd.title, COUNT(strc.id) AS cnt
             FROM schedule_task_report_cause_of_delays strc
             JOIN cause_of_delays cd ON cd.id=strc.cause_of_delay_id
             WHERE strc.activity_id=$actid GROUP BY cd.id, cd.title"
        )->queryAll();
        $total_cod      = array_sum(array_column($cod_rows, 'cnt'));
        $cause_of_delay = array_map(fn($r) => [
            'name'  => $r['title'],
            'count' => (int)$r['cnt'],
            'pct'   => $total_cod > 0 ? round($r['cnt'] / $total_cod * 100) : 0,
        ], $cod_rows);

        $res_rows = $db->createCommand(
            "SELECT r.Name AS name, strr.count AS cnt
             FROM schedule_task_report_resources strr
             JOIN resources r ON r.Resource_Id=strr.res_id
             WHERE strr.activity_id=$actid
             ORDER BY strr.count DESC LIMIT 8"
        )->queryAll();

        $lrd = $db->createCommand(
            "SELECT MAX(report_date) AS last_date FROM schedule_progress_report_log
             WHERE activity_id=$actid AND currentqty>0"
        )->queryOne();
        $last_reported_date = ($lrd && !empty($lrd['last_date'])) ? $lrd['last_date'] : '';

        $spr = $db->createCommand(
            "SELECT start_date FROM schedule_progress_report WHERE activity_id=$actid LIMIT 1"
        )->queryOne();
        $reported_start = ($spr && !empty($spr['start_date']) && $spr['start_date'] != '0000-00-00') ? $spr['start_date'] : '';
        $planned_start  = (!empty($act['start_date']) && $act['start_date'] != '0000-00-00') ? $act['start_date'] : '';
        $act_start_date = ($planned_start && $reported_start)
            ? min($planned_start, $reported_start)
            : ($reported_start ?: $planned_start);

        $planned_per_day = ($b_duration > 0 && $target_qty > 0) ? round($target_qty / $b_duration, 3) : 0;
        $target_prod     = $planned_per_day;
        $elapsed         = 0;
        $start_delay     = 0;

        if ($act_start_date && $last_reported_date && $actual_qty > 0) {
            $elapsed      = max(1, (strtotime($last_reported_date) - strtotime($act_start_date)) / 86400 + 1);
            $actual_prod  = round($actual_qty / $elapsed, 3);
            $actual_cycle = round(($elapsed / $actual_qty) * $wh, 3);
            $cap_max      = round($elapsed * $wh, 2);
            $cap_used     = round(max(0, $cap_max - $cum_break), 2);
        } elseif ($planned_start && $actual_qty == 0 && strtotime($planned_start) < strtotime(date('Y-m-d'))) {
            $start_delay = (int)floor((strtotime(date('Y-m-d')) - strtotime($planned_start)) / 86400);
            $elapsed     = $start_delay;
        }

        $projected_duration = ($actual_qty > 0 && $elapsed > 0)
            ? (int)round($elapsed / $actual_qty * $target_qty)
            : ($start_delay > 0 ? $b_duration + $start_delay : 0);

        $sa_act      = $db->createCommand("SELECT activity_id FROM scheduleactivities WHERE id=$actid")->queryOne();
        $wbn_id      = $sa_act ? (int)$sa_act['activity_id'] : 0;
        $wbn_row     = $wbn_id ? $db->createCommand("SELECT activity_Id FROM workgroup_activities_new WHERE id=$wbn_id")->queryOne() : null;
        $masterActId = ($wbn_row && $wbn_row['activity_Id']) ? (int)$wbn_row['activity_Id'] : $wbn_id;

        $task_rows = $actid ? $db->createCommand(
            "SELECT stn.task_Id AS task_id, COALESCE(stn.task_name, at.task_name) AS task_name, COALESCE(stn.task_unit, at.task_unit) AS task_unit,
                    COALESCE(stn.task_productivity, 0) AS productivity,
                    COALESCE(stn.task_resource_units, 1) AS resource_units,
                    COALESCE(stn.task_qty, 0) AS task_qty,
                    COALESCE(stn.Budgeted_Duration, 0) AS planned_duration
             FROM schedule_task_new stn
             LEFT JOIN activity_tasks at ON at.id = stn.task_Id
             WHERE stn.activity_Id=" . (int)$actid . " AND stn.status = 0 AND stn.task_Id > 0
             ORDER BY COALESCE(stn.sort_order, 999999), stn.id"
        )->queryAll() : [];

        $taskMbQty = [];
        $mbRows    = $db->createCommand(
            "SELECT entries FROM wo_measurement_book WHERE project_id=$pid AND sent_status=1"
        )->queryAll();
        foreach ($mbRows as $mbRow) {
            foreach (json_decode($mbRow['entries'] ?? '[]', true) ?: [] as $entry) {
                if ((string)($entry['activity_id'] ?? '') !== (string)$wbn_id) continue;
                foreach ($entry['tasks'] ?? [] as $t) {
                    $tid = (int)($t['task_id'] ?? 0);
                    if (!$tid) continue;
                    $taskMbQty[$tid] = ($taskMbQty[$tid] ?? 0) + (float)($t['work_done'] ?? 0);
                }
            }
        }

        // Task map: exact copy of _buildKpi() task closure
        $tasks = array_map(function($t) use ($target_qty, $actual_qty, $elapsed, $taskMbQty) {
            $tqu    = (float)$t['task_qty'];
            $actual = ($elapsed > 0 && $actual_qty > 0 && $tqu > 0)
                ? round($actual_qty * $tqu / $elapsed, 3) : 0;
            $mbQty  = $taskMbQty[(int)$t['task_id']] ?? 0;
            return [
                'name'             => $t['task_name'],
                'unit'             => $t['task_unit'],
                'val'              => round((float)$t['productivity'] * max(1, (float)$t['resource_units']), 3),
                'actual'           => $actual,
                'qty'              => round($tqu * $target_qty, 3),
                'planned_duration' => (float)$t['planned_duration'],
                'actual_duration'  => ($elapsed > 0 && $mbQty > 0) ? round($elapsed / $mbQty, 3) : 0,
            ];
        }, $task_rows);

        // Return: exact field names and values from _buildKpi() + status wrapper
        return [
            'status'              => 'ok',
            'activity_id'         => $actid,
            'activity_name'       => $act['name'],
            'work_done_pct'       => $work_done_pct,
            'target_qty'          => $target_qty,
            'actual_qty'          => $actual_qty,
            'unit'                => $unit,
            'duration'            => $duration,
            'b_duration'          => $b_duration,
            'act_start_date'      => $act_start_date,
            'last_reported_date'  => $last_reported_date ?: null,
            'planned_per_day'     => $planned_per_day,
            'resource_units'      => $resource_units,
            'target_productivity' => $target_prod,
            'actual_productivity' => $actual_prod,
            'wh'                  => $wh,
            'target_cycle_time'   => $target_cycle,
            'actual_cycle_time'   => $actual_cycle,
            'cap_max'             => $cap_max,
            'cap_used'            => $cap_used,
            'cause_of_delay'      => $cause_of_delay,
            'resources'           => $res_rows,
            'tasks'               => $tasks,
            'elapsed'             => (int)round($elapsed),
            'start_delay'         => $start_delay,
            'projected_duration'  => $projected_duration,
            'planned_end_date'    => $act['end_date'] ?? '',
            'reported_start_date' => $reported_start ?: '',
            'adj_start_date'      => $planned_start ?: $act_start_date,
            'adj_end_date'        => $planned_start
                ? date('Y-m-d', strtotime($planned_start . ' +' . (max(1, $b_duration) - 1) . ' days'))
                : ($act['end_date'] ?? ''),
            'critical'            => (($act['critical_status'] ?? '') === 'Yes'),
            'project_name'        => $act['project_name'],
        ];
    }

    private function toolGetScheduleActivities($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid    = (int)$project['Project_Id'];
        $filter = $input['filter'] ?? 'all';
        $extra  = '';
        switch ($filter) {
            case 'critical':  $extra = "AND sa.critical_status='Yes'"; break;
            case 'completed': $extra = "AND sa.completed_status=1"; break;
            case 'ongoing':   $extra = "AND sa.completed_status=0 AND pr.report_count>0"; break;
        }

        // Mirror actionPerformancedashboard(): compute projected_duration the same way the dashboard does.
        // Delayed = not completed AND:
        //   - ongoing (has progress): projected_duration > old_duration
        //   - upcoming (no progress): start_date < today
        $rows = $db->createCommand("
            SELECT sa.name, sa.start_date, sa.end_date,
                   sa.old_duration AS planned_duration, sa.quantity, sa.unit,
                   sa.completed_status, sa.critical_status,
                   COALESCE(pr.report_count, 0) AS report_count,
                   COALESCE(pr.cumulated_qty, 0) AS qty_done,
                   pr.spr_start_date,
                   CASE WHEN sa.quantity>0 AND COALESCE(pr.cumulated_qty,0)>0
                        THEN ROUND(COALESCE(pr.cumulated_qty,0)/sa.quantity*100,1)
                        WHEN sa.completed_status=1 THEN 100 ELSE 0 END AS progress_pct,
                   CASE
                       WHEN pr.cumulated_qty>0 AND sa.quantity>0
                            AND pr.spr_start_date IS NOT NULL AND pr.spr_start_date!='0000-00-00'
                       THEN ROUND(
                              (DATEDIFF(pr.last_report_date, pr.spr_start_date) + 1)
                              / pr.cumulated_qty * sa.quantity
                            )
                       ELSE NULL
                   END AS projected_duration
            FROM scheduleactivities sa
            LEFT JOIN (
                SELECT spr.activity_id,
                       COUNT(*) AS report_count,
                       MAX(spr.cumulated_qty) AS cumulated_qty,
                       MIN(spr.start_date) AS spr_start_date,
                       COALESCE(MAX(sprl.report_date), MAX(spr.updated_at)) AS last_report_date
                FROM schedule_progress_report spr
                LEFT JOIN schedule_progress_report_log sprl
                       ON sprl.activity_id=spr.activity_id AND sprl.currentqty>0
                GROUP BY spr.activity_id
            ) pr ON pr.activity_id=sa.id
            WHERE sa.projectId=:pid AND sa.status=0 {$extra}
            ORDER BY sa.start_date ASC LIMIT 200
        ", [':pid' => $pid])->queryAll();

        $today = date('Y-m-d');

        // Apply delayed filter in PHP (same logic as dashboard JS toBarItems())
        if ($filter === 'delayed') {
            $rows = array_values(array_filter($rows, function($a) use ($today) {
                if ((int)$a['completed_status'] === 1) return false;
                $hasProgress = (int)$a['report_count'] > 0;
                if ($hasProgress) {
                    // Ongoing: delayed if projected_duration > planned_duration
                    $proj = $a['projected_duration'];
                    return $proj !== null && (float)$proj > (float)$a['planned_duration'];
                } else {
                    // Upcoming: delayed if planned start has already passed
                    return !empty($a['start_date']) && $a['start_date'] !== '0000-00-00'
                        && $a['start_date'] < $today;
                }
            }));
        }

        if (empty($rows)) return ['status' => 'no_data', 'reason' => "No {$filter} activities found for \"{$project['Name']}\"."];

        return [
            'status'     => 'ok',
            'project'    => $project['Name'],
            'filter'     => $filter,
            'count'      => count($rows),
            'activities' => array_map(function($a) use ($today) {
                $hasProgress = (int)$a['report_count'] > 0;
                $proj        = $a['projected_duration'] !== null ? (int)$a['projected_duration'] : null;
                $planned     = (int)$a['planned_duration'];
                // Days overdue: ongoing → proj - planned; upcoming → today - start_date
                if ($hasProgress) {
                    $days_overdue = ($proj !== null && $proj > $planned) ? $proj - $planned : 0;
                } else {
                    $days_overdue = (!empty($a['start_date']) && $a['start_date'] < $today)
                        ? (int)floor((strtotime($today) - strtotime($a['start_date'])) / 86400)
                        : 0;
                }
                return [
                    'name'                => $a['name'],
                    'start_date'          => $a['start_date'],
                    'end_date'            => $a['end_date'],
                    'planned_duration'    => $planned,
                    'projected_duration'  => $proj,
                    'planned_qty'         => (float)$a['quantity'],
                    'qty_done'            => (float)$a['qty_done'],
                    'unit'                => $a['unit'],
                    'progress_percent'    => (float)$a['progress_pct'],
                    'is_completed'        => (int)$a['completed_status'] === 1,
                    'is_critical'         => $a['critical_status'] === 'Yes',
                    'has_progress'        => $hasProgress,
                    'days_overdue'        => $days_overdue,
                ];
            }, $rows),
        ];
    }

    private function toolGetMaterials($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $materialName = trim($input['material_name'] ?? '');
        $matFilter    = '';
        $params       = [':pid' => $pid];
        if ($materialName !== '') {
            $matFilter = "AND r.Name LIKE :mname";
            $params[':mname'] = '%' . $materialName . '%';
        }

        $grns = $db->createCommand("
            SELECT r.Name AS material, r.Unit,
                   SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))) AS total_qty,
                   SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))*g.GRN_Rate) AS total_value,
                   MAX(g.GRN_Date) AS last_grn_date
            FROM goods_received_note g
            JOIN resources r ON r.Resource_Id=g.GRN_Item
            JOIN purchase_orders po ON po.order_id=g.GRN_Purchase_Order
            WHERE po.project_id=:pid AND g.delete_status=0 AND po.delete_status=0 {$matFilter}
            GROUP BY r.Resource_Id, r.Name, r.Unit ORDER BY total_value DESC LIMIT 100
        ", $params)->queryAll();

        $pos = $db->createCommand("
            SELECT por.resource_name AS material, por.unit,
                   SUM(por.qnty) AS ordered_qty, SUM(por.amount) AS ordered_value,
                   COUNT(DISTINCT po.order_id) AS po_count
            FROM purchase_order_resources por
            JOIN purchase_orders po ON po.order_id=por.order_id
            WHERE po.project_id=:pid AND po.delete_status=0 AND por.delete_status=0
            GROUP BY por.resource_name, por.unit ORDER BY ordered_value DESC LIMIT 100
        ", [':pid' => $pid])->queryAll();

        if (empty($grns) && empty($pos)) {
            return ['status' => 'no_data', 'reason' => "No material data found for \"{$project['Name']}\"."];
        }
        return ['status' => 'ok', 'project' => $project['Name'], 'grn_received' => $grns ?: [], 'purchase_orders' => $pos ?: []];
    }

    private function toolGetStock($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $materialName = trim($input['material_name'] ?? '');
        $matFilter    = '';
        $params       = [':pid' => $pid];
        if ($materialName !== '') {
            $matFilter = "AND LOWER(r.Name) LIKE :mname";
            $params[':mname'] = '%' . strtolower($materialName) . '%';
        }

        $rows = $db->createCommand("
            SELECT r.Name AS material, r.Unit,
                   SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))) AS total_received,
                   MAX(g.GRN_Date) AS last_grn_date
            FROM goods_received_note g
            JOIN resources r ON r.Resource_Id=g.GRN_Item
            WHERE g.GRN_Project=:pid AND g.delete_status=0 {$matFilter}
            GROUP BY r.Resource_Id, r.Name, r.Unit ORDER BY r.Name ASC LIMIT 100
        ", $params)->queryAll();

        if (empty($rows)) {
            return ['status' => 'no_data', 'reason' => "No GRN receipts found for \"{$project['Name']}\"" . ($materialName ? " matching \"{$materialName}\"" : '') . '.'];
        }
        return [
            'status'  => 'ok',
            'project' => $project['Name'],
            'count'   => count($rows),
            'stock'   => array_map(fn($r) => [
                'material'       => $r['material'],
                'unit'           => $r['Unit'],
                'total_received' => round((float)$r['total_received'], 3),
                'last_grn_date'  => $r['last_grn_date'],
            ], $rows),
        ];
    }

    /**
     * Resource View of the Project Estimate (user 2026-12-22): a RESOURCE's own unit cost, kept apart from the
     * unit cost of the activities it is used in. Same figures as EstimatereportController::actionGet's resource_view:
     * quantity = Σ consumption per unit × activity quantity, amount = Σ rate × that quantity, rate = amount ÷ quantity.
     * Read-only (the estimate screen's own sync writes are not repeated here).
     */
    private function toolGetResourceRates($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;
        $pid = (int)$project['Project_Id'];
        $rows = $db->createCommand("
            SELECT pern.resource_Id AS rid, COALESCE(NULLIF(r.Name, ''), pern.display_name, '') AS name, COALESCE(r.Unit, '') AS unit,
                   COALESCE(rt.Name, 'Other') AS type, pern.rate, pern.quantity AS per_unit, wa.activity_Name AS activity, pern.task_ids,
                   COALESCE((SELECT MAX(sa.quantity) FROM scheduleactivities sa WHERE sa.activity_id = wa.id AND sa.projectId = :p1 AND sa.status = 0),
                            (SELECT MAX(pe.activity_qty) FROM pricing_estimate_new pe WHERE pe.activity_Id = wa.id AND pe.project_Id = :p2 AND pe.pricing_status = 0), 0) AS act_qty
            FROM pricing_estimate_resources_new pern
            JOIN workgroup_activities_new wa ON wa.id = pern.activity_id AND wa.project_Id = :p3 AND wa.pr_status = 0
            LEFT JOIN resources r ON r.Resource_Id = pern.resource_Id
            LEFT JOIN resourcetype rt ON rt.ResourceType_Id = pern.resourcetype_Id
            WHERE pern.project_id = :p4 AND pern.pricing_status = 0",
            [':p1' => $pid, ':p2' => $pid, ':p3' => $pid, ':p4' => $pid])->queryAll();
        // Actual average rate of what has been procured to date (user 2026-12-22), whole project:
        // goods = Σ(GRN qty × PO rate) ÷ Σ GRN qty (the GRN basis the dashboards use); sub-contract = Σ(MB rate × work done) ÷ Σ work done.
        $grn = [];
        foreach ($db->createCommand(
            "SELECT por.resource_id AS rid, SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4)) * por.rate) AS val, SUM(CAST(g.GRN_Quantity AS DECIMAL(15,4))) AS qty
             FROM purchase_order_resources por
             JOIN goods_received_note g ON g.GRN_Purchase_Order = por.order_id AND g.GRN_Item = por.resource_id
             JOIN purchase_orders po ON po.order_id = por.order_id
             WHERE po.project_id = :p AND po.delete_status = 0 AND por.delete_status = 0
             GROUP BY por.resource_id", [':p' => $pid])->queryAll() as $g) $grn[(int)$g['rid']] = $g;
        $taskVal = []; $taskQty = [];
        foreach ($db->createCommand("SELECT entries FROM wo_measurement_book WHERE project_id = :p AND sent_status = 1 AND delete_status = 0", [':p' => $pid])->queryColumn() as $en) {
            foreach (json_decode($en ?? '[]', true) ?: [] as $entry) foreach ($entry['tasks'] ?? [] as $t) {
                $tid = (int)($t['task_id'] ?? 0); if (!$tid) continue;
                $taskVal[$tid] = ($taskVal[$tid] ?? 0) + (float)($t['rate'] ?? 0) * (float)($t['work_done'] ?? 0);
                $taskQty[$tid] = ($taskQty[$tid] ?? 0) + (float)($t['work_done'] ?? 0);
            }
        }
        $fn = strtolower(trim((string)($input['resource_name'] ?? ''))); $ft = strtolower(trim((string)($input['resource_type'] ?? '')));
        $res = [];
        foreach ($rows as $x) {
            if ($fn !== '' && strpos(strtolower($x['name']), $fn) === false) continue;
            if ($ft !== '' && strpos(strtolower($x['type']), $ft) === false) continue;
            $k = $x['rid'] ? 'r' . (int)$x['rid'] : 'n' . strtolower(trim($x['name']));
            if (!isset($res[$k])) $res[$k] = ['resource' => $x['name'], 'type' => $x['type'], 'unit' => $x['unit'], 'quantity' => 0.0, 'amount' => 0.0, 'rates_seen' => [], 'used_in' => [], 'rid' => (int)$x['rid'], 'tasks' => []];
            foreach (array_filter(array_map('intval', explode(',', (string)$x['task_ids']))) as $tid) $res[$k]['tasks'][$tid] = true;
            $q = (float)$x['per_unit'] * (float)$x['act_qty'];
            $res[$k]['quantity'] += $q;
            $res[$k]['amount']   += (float)$x['rate'] * $q;
            $res[$k]['rates_seen'][(string)round((float)$x['rate'], 2)] = true;
            $res[$k]['used_in'][$x['activity']] = true;
        }
        $out = [];
        foreach ($res as $x) {
            if (abs($x['amount']) < 0.005 && abs($x['quantity']) < 0.0005) continue;
            $rates = array_keys($x['rates_seen']);
            $isSub = (bool)preg_match('/sub.?contract/i', $x['type']);
            $actRate = null; $actQty = null; $basis = null;
            if ($isSub) {
                $v = 0.0; $q = 0.0; foreach (array_keys($x['tasks']) as $tid) { $v += $taskVal[$tid] ?? 0; $q += $taskQty[$tid] ?? 0; }
                if ($q > 0) { $actRate = round($v / $q, 2); $actQty = round($q, 3); $basis = 'measurement books'; }
            } elseif ($x['rid'] && isset($grn[$x['rid']]) && (float)$grn[$x['rid']]['qty'] > 0) {
                $actRate = round((float)$grn[$x['rid']]['val'] / (float)$grn[$x['rid']]['qty'], 2); $actQty = round((float)$grn[$x['rid']]['qty'], 3); $basis = 'GRN receipts at PO rates';
            }            $out[] = ['resource' => $x['resource'], 'type' => $x['type'], 'unit' => $x['unit'],
                      'estimated_rate' => $x['quantity'] > 0 ? round($x['amount'] / $x['quantity'], 2) : (count($rates) === 1 ? (float)$rates[0] : null),
                      'rate_differs_by_activity' => count($rates) > 1 ? array_map('floatval', $rates) : null,
                      'quantity' => round($x['quantity'], 3), 'amount' => round($x['amount'], 2),
                      'actual_avg_rate' => $actRate, 'actual_qty_to_date' => $actQty, 'actual_basis' => $basis ?: 'nothing procured or measured yet',
                      'used_in_activities' => array_keys($x['used_in'])];
        }
        usort($out, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
        if (!$out) return ['status' => 'no_data', 'reason' => 'No resource in the estimate matches that name.'];
        return ['status' => 'ok', 'project' => $project['Name'], 'source' => 'Project Estimate - Resource View (estimated rates)',
                'note' => 'Rates are per resource unit (e.g. per ton, per bag, per hour), NOT the unit cost of an activity. estimated_rate = estimate (Resource View); actual_avg_rate = average rate of what has been procured/measured up to today.', 'resources' => $out];
    }

    /**
     * Cost components (user 2026-12-22): Materials = Materials + Purchased Inputs + Consumables; Labour = Sub-contractors +
     * Direct Labour; Equipment = Leased + Owned equipment; Overhead = Support Resources (project overhead and general expenses);
     * Investments on their own line; Profit = contract value - estimated cost. Shares are of the contract value (project card).
     * Amounts are the Resource View amounts, so they add up to the Project Estimate total.
     */
    private function toolGetCostComponents($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;
        $rr = $this->toolGetResourceRates($db, ['project_name' => $project['Name']]);
        if (($rr['status'] ?? '') !== 'ok') return $rr;
        $map = function ($type) {
            $t = strtolower($type);
            if (preg_match('/^material|purchased input|consumable/', $t)) return 'Materials';
            if (preg_match('/sub.?contract|direct labour|labour/', $t))   return 'Labour';
            if (preg_match('/equipment|plant/', $t))                      return 'Equipment';
            if (preg_match('/support/', $t))                              return 'Overhead';
            if (preg_match('/investment/', $t))                           return 'Investments';
            return 'Other';
        };
        $order = ['Materials', 'Labour', 'Equipment', 'Overhead', 'Investments', 'Other'];
        $comp = array_fill_keys($order, ['amount' => 0.0, 'includes' => []]);
        $cost = 0.0;
        foreach ($rr['resources'] as $x) {
            $k = $map($x['type']);
            $comp[$k]['amount'] += (float)$x['amount'];
            $comp[$k]['includes'][$x['type']] = ($comp[$k]['includes'][$x['type']] ?? 0) + (float)$x['amount'];
            $cost += (float)$x['amount'];
        }
        $cv = (float)($project['project_value'] ?? 0);
        $pct = function ($a, $base) { return $base > 0 ? round($a / $base * 100, 1) : null; };
        $rows = [];
        foreach ($order as $k) {
            if (abs($comp[$k]['amount']) < 0.5) continue;
            $inc = []; foreach ($comp[$k]['includes'] as $t => $a) $inc[$t] = round($a, 2);
            $rows[] = ['component' => $k, 'amount' => round($comp[$k]['amount'], 2), 'pct_of_contract' => $pct($comp[$k]['amount'], $cv),
                       'pct_of_cost' => $pct($comp[$k]['amount'], $cost), 'includes' => $inc];
        }
        $profit = $cv > 0 ? $cv - $cost : null;
        if ($profit !== null) $rows[] = ['component' => 'Profit', 'amount' => round($profit, 2), 'pct_of_contract' => $pct($profit, $cv)];
        return ['status' => 'ok', 'project' => $project['Name'], 'source' => 'Project Estimate (Resource View amounts) and project card contract value',
                'contract_value' => $cv ?: null, 'estimated_cost' => round($cost, 2), 'components' => $rows,
                'note' => 'pct_of_contract adds up to 100% with Profit. Quote pct_of_contract unless the user asks for shares of cost.'];
    }

    private function toolGetProjectEstimate($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid  = (int)$project['Project_Id'];
        $rows = $db->createCommand(
            "SELECT pen.activity_qty, COALESCE(SUM(pern.rate*pern.quantity),0) AS unit_cost
             FROM pricing_estimate_new pen
             LEFT JOIN pricing_estimate_resources_new pern
               ON pern.activity_id=pen.activity_Id AND pern.project_id=:pid2 AND pern.pricing_status=0
             WHERE pen.project_Id=:pid AND pen.pricing_status=0
             GROUP BY pen.pricing_estimate_Id, pen.activity_qty",
            [':pid' => $pid, ':pid2' => $pid]
        )->queryAll();

        if (empty($rows)) return ['status' => 'no_data', 'reason' => "No pricing estimate found for \"{$project['Name']}\"."];

        $totalEstimate = 0.0;
        foreach ($rows as $r) { $totalEstimate += (float)$r['activity_qty'] * (float)$r['unit_cost']; }

        $contractValue = (float)$project['project_value'];
        $profitability = $contractValue > 0 ? round($contractValue - $totalEstimate, 2) : null;
        $marginPct     = ($contractValue > 0 && $totalEstimate > 0)
            ? round(($profitability / $contractValue) * 100, 1) : null;

        return [
            'status'                  => 'ok',
            'project'                 => $project['Name'],
            'total_estimate_cost'     => round($totalEstimate, 2),
            'contract_value'          => $contractValue,
            'estimated_profitability' => $profitability,
            'margin_percent'          => $marginPct,
        ];
    }

    private function toolGetWorkOrdersAndMb($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid          = (int)$project['Project_Id'];
        $activityName = trim($input['activity_name'] ?? '');

        $wos = $db->createCommand("
            SELECT wo.WO_Number, wo.Date_requested, wo.Scope,
                   wo.Quantity, wo.Unit, wo.Rate, wo.Total, wo.Duration, wo.start_date,
                   v.Name AS vendor_name, wo.WO_Subject
            FROM work_order wo
            LEFT JOIN vendors v ON v.Vendor_Id=wo.WO_Vendor
            WHERE wo.Project_Id=:pid ORDER BY wo.Date_requested DESC LIMIT 100
        ", [':pid' => $pid])->queryAll();

        $mbs = $db->createCommand("
            SELECT mb.mb_number, mb.mb_date, mb.wo_number, mb.entries
            FROM wo_measurement_book mb
            WHERE mb.project_id=:pid AND mb.delete_status=0 AND mb.sent_status=1
            ORDER BY mb.mb_date DESC LIMIT 100
        ", [':pid' => $pid])->queryAll();

        if (empty($wos) && empty($mbs)) {
            return ['status' => 'no_data', 'reason' => "No work orders or MBs found for \"{$project['Name']}\"."];
        }

        $woResult = array_map(function($wo) {
            $items    = json_decode($wo['WO_Subject'] ?? '[]', true);
            $actNames = is_array($items) ? array_filter(array_column($items, 'activity_name')) : [];
            return [
                'wo_number'  => $wo['WO_Number'],
                'date'       => $wo['Date_requested'],
                'vendor'     => $wo['vendor_name'],
                'scope'      => $wo['Scope'],
                'activities' => array_values($actNames),
                'total'      => (float)$wo['Total'],
            ];
        }, $wos);

        $mbResult = [];
        foreach ($mbs as $mb) {
            $entries = json_decode($mb['entries'] ?? '[]', true) ?: [];
            foreach ($entries as $entry) {
                $entryActName = $entry['activity_name'] ?? '';
                if ($activityName !== '' && stripos($entryActName, $activityName) === false) continue;
                foreach ($entry['tasks'] ?? [] as $task) {
                    $mbResult[] = [
                        'mb_number' => $mb['mb_number'],
                        'date'      => $mb['mb_date'],
                        'wo_number' => $mb['wo_number'],
                        'activity'  => $entryActName,
                        'task'      => $task['task_name'] ?? '',
                        'work_done' => (float)($task['work_done'] ?? 0),
                        'rate'      => (float)($task['rate'] ?? 0),
                        'value'     => round((float)($task['work_done'] ?? 0) * (float)($task['rate'] ?? 0), 2),
                    ];
                }
            }
        }

        return ['status' => 'ok', 'project' => $project['Name'], 'work_orders' => $woResult, 'measurement_books' => $mbResult];
    }

    private function toolGetProjectScheduleSummary($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid = (int)$project['Project_Id'];

        $schedRow = $db->createCommand(
            "SELECT MIN(start_date) AS plan_start, MAX(end_date) AS plan_end,
                    COUNT(*) AS total_acts, SUM(completed_status) AS completed_acts,
                    SUM(CASE WHEN completed_status=0 AND end_date<CURDATE() THEN 1 ELSE 0 END) AS overdue_acts,
                    SUM(CASE WHEN critical_status='Yes' THEN 1 ELSE 0 END) AS critical_acts,
                    SUM(CASE WHEN critical_status='Yes' AND completed_status=0 AND end_date<CURDATE() THEN 1 ELSE 0 END) AS critical_overdue
             FROM scheduleactivities WHERE projectId=:pid AND status=0 AND old_duration>0",
            [':pid' => $pid]
        )->queryOne();

        $progressRow = $db->createCommand(
            "SELECT AVG(CASE WHEN sa.quantity>0 AND rpt.cumulated_qty>0
                              THEN LEAST(rpt.cumulated_qty/sa.quantity*100,100)
                              WHEN sa.completed_status=1 THEN 100 ELSE 0 END) AS actual_pct,
                    AVG(CASE WHEN sa.old_duration>0 AND sa.start_date<=CURDATE()
                              THEN LEAST(DATEDIFF(CURDATE(),sa.start_date)/sa.old_duration*100,100)
                              WHEN sa.completed_status=1 THEN 100 ELSE 0 END) AS planned_pct
             FROM scheduleactivities sa
             LEFT JOIN (SELECT activity_id, MAX(cumulated_qty) AS cumulated_qty
                        FROM schedule_progress_report GROUP BY activity_id) rpt ON rpt.activity_id=sa.id
             WHERE sa.projectId=:pid AND sa.status=0",
            [':pid' => $pid]
        )->queryOne();

        $critDelay = $db->createCommand(
            "SELECT MAX(DATEDIFF(CURDATE(),end_date)) AS max_delay
             FROM scheduleactivities
             WHERE projectId=:pid AND status=0 AND critical_status='Yes' AND completed_status=0 AND end_date<CURDATE()",
            [':pid' => $pid]
        )->queryScalar();

        $actualPct  = round((float)($progressRow['actual_pct']  ?? 0), 1);
        $plannedPct = round((float)($progressRow['planned_pct'] ?? 0), 1);
        $planEnd    = $schedRow['plan_end'] ?? null;
        $critDelay  = max(0, (int)($critDelay ?? 0));
        $forecastEnd = ($planEnd && $critDelay > 0)
            ? date('Y-m-d', strtotime($planEnd . ' +' . $critDelay . ' days'))
            : $planEnd;

        return [
            'status'                => 'ok',
            'project'               => $project['Name'],
            'plan_start'            => $schedRow['plan_start'] ?? null,
            'plan_end'              => $planEnd,
            'forecast_end'          => $forecastEnd,
            'critical_delay_days'   => $critDelay,
            'total_activities'      => (int)($schedRow['total_acts']      ?? 0),
            'completed_activities'  => (int)($schedRow['completed_acts']  ?? 0),
            'overdue_activities'    => (int)($schedRow['overdue_acts']    ?? 0),
            'critical_activities'   => (int)($schedRow['critical_acts']   ?? 0),
            'critical_overdue'      => (int)($schedRow['critical_overdue']?? 0),
            'actual_progress_pct'   => $actualPct,
            'planned_progress_pct'  => $plannedPct,
            'schedule_variance_pct' => round($actualPct - $plannedPct, 1),
        ];
    }

    private function toolQueryDatabase($db, $input)
    {
        $sql    = trim($input['sql']    ?? '');
        $reason = trim($input['reason'] ?? '');
        if ($sql === '') return ['status' => 'no_data', 'reason' => 'No SQL provided.'];

        $err = $this->validateSelectOnly($sql);
        if ($err) return ['status' => 'rejected', 'reason' => $err];

        if (!preg_match('/\bLIMIT\s+\d+/i', $sql)) {
            $sql = rtrim($sql, '; ') . ' LIMIT 50';
        } else {
            $sql = preg_replace_callback('/\bLIMIT\s+(\d+)/i', fn($m) => 'LIMIT ' . min((int)$m[1], 50), $sql);
        }

        try {
            $rows = $db->createCommand($sql)->queryAll();
        } catch (\Exception $e) {
            return ['status' => 'error', 'reason' => 'Query failed: ' . $e->getMessage()];
        }

        if (empty($rows)) return ['status' => 'no_data', 'reason' => 'Query returned no rows.', 'query_used' => $sql];

        return ['status' => 'ok', 'row_count' => count($rows), 'rows' => $rows, 'query_used' => $sql, 'query_reason' => $reason];
    }

    // ── Tool: Cost Variance Drivers ─────────────────────────────────────────
    // Per-resource price variance + usage variance for every activity in scope.
    // Scope: project | group (group_name) | iow (iow_name) | activity (activity_name)
    // top_n: optional, limits output to N resources by |total_variance| descending.
    private function toolGetCostVarianceDrivers($db, $input)
    {
        $project = $this->resolveProject($db, $input['project_name'] ?? '');
        if (isset($project['status'])) return $project;

        $pid     = (int)$project['Project_Id'];
        $topN    = isset($input['top_n']) ? max(1, (int)$input['top_n']) : null;
        $scope   = strtolower(trim($input['scope'] ?? 'project'));

        // Load full activity cost data (already computes per-resource fields)
        $actData = $this->computeActivityCosts($db, $pid);
        if (empty($actData)) {
            return ['status' => 'no_data', 'reason' => "No cost data found for \"{$project['Name']}\"."];
        }

        // Optionally resolve hierarchy maps for group/iow filtering
        $filterIds = null; // null = all activities

        if ($scope === 'activity') {
            $actName = trim($input['activity_name'] ?? '');
            if ($actName === '') return ['status' => 'no_data', 'reason' => 'activity_name is required when scope=activity.'];
            $matches = $this->resolveActivity($db, $pid, $actName);
            if (empty($matches)) return ['status' => 'no_data', 'reason' => "No activity found matching \"{$actName}\"."];
            $filterIds = array_column($matches, 'id');

        } elseif ($scope === 'iow') {
            $iowFilter = strtolower(trim($input['iow_name'] ?? ''));
            $iowRows = $db->createCommand(
                "SELECT wg.Workgroup_Id AS iow_id FROM workgroups_new wg WHERE wg.Project_Id=:pid AND wg.pricing_status=0
                 AND LOWER(COALESCE(wg.name,'')) LIKE :n",
                [':pid' => $pid, ':n' => '%' . $iowFilter . '%']
            )->queryAll();
            if (empty($iowRows)) return ['status' => 'no_data', 'reason' => "No IOW found matching \"{$input['iow_name']}\"."];
            $iowIds = array_column($iowRows, 'iow_id');
            $filterIds = $this->_schedIdsForIows($db, $pid, $iowIds);

        } elseif ($scope === 'group') {
            $grpFilter = strtolower(trim($input['group_name'] ?? ''));
            $grpRows = $db->createCommand(
                "SELECT ig.id FROM iow_groups ig
                 JOIN workgroups_new wg ON wg.iowGroupid=ig.id AND wg.project_Id=:pid AND wg.pricing_status=0
                 WHERE LOWER(ig.name) LIKE :n GROUP BY ig.id",
                [':pid' => $pid, ':n' => '%' . $grpFilter . '%']
            )->queryAll();
            if (empty($grpRows)) return ['status' => 'no_data', 'reason' => "No group found matching \"{$input['group_name']}\"."];
            $grpIds = array_column($grpRows, 'id');
            $iowRows = $db->createCommand(
                "SELECT id AS iow_id FROM workgroups_new WHERE project_Id=:pid AND pricing_status=0
                 AND iowGroupid IN (" . implode(',', array_map('intval', $grpIds)) . ")",
                [':pid' => $pid]
            )->queryAll();
            $iowIds = array_column($iowRows, 'iow_id');
            $filterIds = $this->_schedIdsForIows($db, $pid, $iowIds);
        }

        // Aggregate variance per resource across all in-scope activities
        $byResource  = [];
        $actSummary  = []; // per-activity ECWD/ACWD for verification

        foreach ($actData as $schedId => $actInfo) {
            if ($filterIds !== null && !in_array($schedId, $filterIds)) continue;
            if (!$actInfo['has_actual']) continue; // skip activities with no site data

            $lastQty  = (float)$actInfo['lastQty'];
            $schedQty = (float)$actInfo['schedQty'];

            $actSummary[] = [
                'activity' => $actInfo['name'],
                'ecwd'     => $actInfo['estwd'],
                'acwd'     => $actInfo['actwd'],
                'saving'   => round($actInfo['estwd'] - $actInfo['actwd'], 2),
            ];

            foreach ($actInfo['resources'] as $r) {
                if (!$r['has_actual']) continue;

                $estUnit  = (float)$r['est_unit_cost'];
                $effUnit  = (float)$r['effective_act_unit']; // = act_unit_cost when not null
                $planned  = (float)$r['planned_consumption']; // per schedule unit
                $actual   = (float)$r['actual_consumption'];  // per schedule unit

                // Variance on work-done basis (ECWD − ACWD), scaled by lastQty
                // Price variance = (actual_rate − est_rate) × actual_consumption × lastQty
                $priceVar = ($effUnit - $estUnit) * $actual * $lastQty;

                // Usage variance = (actual_consumption − planned_consumption) × est_rate × lastQty
                $usageVar = ($actual - $planned) * $estUnit * $lastQty;

                $totalVar = $priceVar + $usageVar;

                $resTypeName = $r['resource_type_name'] ?? $r['resource_type'] ?? '';
                $key = $r['resource_name'] . '||' . $resTypeName;
                if (!isset($byResource[$key])) {
                    $byResource[$key] = [
                        'resource_name'      => $r['resource_name'],
                        'resource_type'      => $resTypeName,
                        'est_rate'           => $estUnit,
                        'act_rate'           => $effUnit,
                        'planned_per_unit'   => $planned,
                        'actual_per_unit'    => $actual,
                        'qty_done'           => 0.0,
                        'planned_total'      => 0.0,
                        'actual_total'       => 0.0,
                        'price_variance'     => 0.0,
                        'usage_variance'     => 0.0,
                        'total_variance'     => 0.0,
                        'activity_count'     => 0,
                    ];
                }
                $byResource[$key]['qty_done']      += $lastQty;
                $byResource[$key]['planned_total']  += round($planned * $lastQty, 3);
                $byResource[$key]['actual_total']   += round($actual  * $lastQty, 3);
                $byResource[$key]['price_variance'] += $priceVar;
                $byResource[$key]['usage_variance'] += $usageVar;
                $byResource[$key]['total_variance'] += $totalVar;
                $byResource[$key]['activity_count'] += 1;
            }
        }

        if (empty($byResource)) {
            return ['status' => 'no_data', 'reason' => 'No activities with recorded site data found in this scope.'];
        }

        // Build result rows with driver labels
        $rows = [];
        foreach ($byResource as $item) {
            $priceVar = round($item['price_variance'], 2);
            $usageVar = round($item['usage_variance'], 2);
            $totalVar = round($item['total_variance'], 2);

            $absPriceVar = abs($priceVar);
            $absUsageVar = abs($usageVar);

            if ($absPriceVar >= $absUsageVar) {
                $primaryDriver = 'price';
                if ($priceVar > 0)      $likelyCause = 'rate_increase';
                elseif ($priceVar < 0)  $likelyCause = 'rate_saving';
                else                    $likelyCause = 'on_plan';
            } else {
                $primaryDriver = 'usage';
                $resType = strtolower($item['resource_type']);
                if ($usageVar > 0) {
                    if (in_array($resType, ['material', 'materials'])) $likelyCause = 'wastage_or_yield';
                    else                                                $likelyCause = 'productivity_shortfall';
                } else {
                    if (in_array($resType, ['material', 'materials'])) $likelyCause = 'better_yield';
                    else                                                $likelyCause = 'productivity_gain';
                }
            }

            $rows[] = [
                'resource_name'    => $item['resource_name'],
                'resource_type'    => $item['resource_type'],
                'est_rate'         => round($item['est_rate'], 2),
                'act_rate'         => round($item['act_rate'], 2),
                'planned_total'    => round($item['planned_total'], 3),
                'actual_total'     => round($item['actual_total'], 3),
                'qty_done'         => round($item['qty_done'], 3),
                'price_variance'   => $priceVar,
                'usage_variance'   => $usageVar,
                'total_variance'   => $totalVar,
                'primary_driver'   => $primaryDriver,
                'likely_cause'     => $likelyCause,
                'activity_count'   => $item['activity_count'],
            ];
        }

        // Sort by |total_variance| descending
        usort($rows, fn($a, $b) => abs($b['total_variance']) <=> abs($a['total_variance']));

        if ($topN !== null) {
            $rows = array_slice($rows, 0, $topN);
        }

        // Summary totals
        $sumPrice = round(array_sum(array_column($rows, 'price_variance')), 2);
        $sumUsage = round(array_sum(array_column($rows, 'usage_variance')), 2);
        $sumTotal = round(array_sum(array_column($rows, 'total_variance')), 2);

        return [
            'status'          => 'ok',
            'project'         => $project['Name'],
            'scope'           => $scope,
            'scope_label'     => $input['group_name'] ?? $input['iow_name'] ?? $input['activity_name'] ?? 'all',
            'total_price_variance' => $sumPrice,
            'total_usage_variance' => $sumUsage,
            'total_variance'       => $sumTotal,
            'drivers'         => $rows,
            'activity_est_acoa'    => $actSummary,
            'note'            => 'Positive variance = cost overrun vs plan. Negative = saving vs plan. Only resources with recorded site data are included. total_variance should equal sum of (est - acoa) across activity_est_acoa.',
        ];
    }

    // =======================================================================
    // check_roi_health — see docs/dashboard-chatbot-roi-health-tool.md
    // section 3 for the full spec. Sits above get_cost_variance_drivers
    // and diagnose_productivity_gap: flags which ROI driver(s) are out of
    // tolerance, does NOT diagnose root cause. All computation below is
    // deterministic PHP — the LLM's job is limited to narrating the
    // returned drivers array (see the system prompt's "SHOWING ROI
    // HEALTH RESULTS" section) and deciding whether to follow up with
    // get_cost_variance_drivers / diagnose_productivity_gap on a failing
    // driver. Never invents a projected ROI, root cause, or
    // recommendation not backed by a tool call.
    //
    // Live current values, no caching, per call:
    //   - PUR / CDE: same cost-weighted, per-activity-blended formula as
    //     ProjectsmainController::computeRoiThresholds() (this tool calls
    //     that same method directly, in "current" mode — see
    //     computeRoiThresholds's own doc comment for the exact PUR/CDE
    //     derivation). Reused rather than re-implemented so the live
    //     values and the baseline thresholds can never silently drift
    //     apart from using two different formulas.
    //   - cost_variance_adverse_pct: total_variance from
    //     toolGetCostVarianceDrivers(), expressed as a % of the SAME
    //     planned-cost basis used to derive cost_variance_max_adverse_pct
    //     at baseline (so the two are directly comparable).
    //   - critical_path_float_days: MIN(scheduleactivities.float_duration)
    //     across activities where critical_status='Yes' for this project
    //     — the tightest float buffer currently remaining on the
    //     critical path.
    // Accepts EITHER project_id (the spec's literal signature,
    // check_roi_health(project_id: int)) or project_name (fuzzy-matched,
    // same convention as every other tool here so the LLM can resolve a
    // project mentioned by name in conversation without a separate
    // lookup step first).
    /**
     * Public wrapper around toolCheckRoiHealth() for callers outside the
     * chatbot tool-calling flow (e.g. the RoiHealthCronHelper console
     * command), which need the exact same PHP-computed result without
     * going through actionChat()/executeTool(). Same convention as
     * ProjectsmainController::computeRoiThresholds() being called
     * directly by toolCheckRoiHealth() above.
     */
    public function checkRoiHealthForProject($projectId)
    {
        $db = Yii::$app->db;
        return $this->toolCheckRoiHealth($db, ['project_id' => (int)$projectId]);
    }

    private function toolCheckRoiHealth($db, $input)
    {
        $pid = (int)($input['project_id'] ?? 0);
        if ($pid > 0) {
            $projRow = $db->createCommand(
                "SELECT Project_Id, Name FROM projects WHERE Project_Id=:pid AND Status=0",
                [':pid' => $pid]
            )->queryOne();
            if (!$projRow) {
                return ['status' => 'no_data', 'reason' => "No active project found with project_id {$pid}."];
            }
        } else {
            $projRow = $this->resolveProject($db, $input['project_name'] ?? '');
            if (isset($projRow['status'])) return $projRow;
            $pid = (int)$projRow['Project_Id'];
        }

        // Baseline thresholds row — must already exist (built by
        // compute_roi_thresholds in a prior session/step). This tool does
        // NOT create it if missing; check_roi_health only compares
        // against an existing baseline.
        $thresholds = $db->createCommand(
            "SELECT * FROM roi_target_thresholds WHERE project_id=:pid",
            [':pid' => $pid]
        )->queryOne();
        if (!$thresholds) {
            return ['status' => 'no_data', 'reason' => "No ROI target thresholds have been set for \"{$projRow['Name']}\" yet. Run compute_roi_thresholds for this project first."];
        }

        // Live current PUR/CDE — same cost-weighted per-activity-blended
        // formula as the baseline, computed fresh (no caching). Reuses
        // ProjectsmainController::computeRoiThresholds() in "current"
        // mode (targetRoiPct/criticalFloatMinDays args are irrelevant to
        // the PUR/CDE/cost fields we read back out — only pur_min/
        // cde_min/cost_variance_max_adverse_pct here represent CURRENT
        // live values, not the stored baseline, because this call does
        // NOT persist — see the $persist=false param).
        $projectsmainCtrl = new \app\controllers\ProjectsmainController('projectsmain', Yii::$app);
        $live = $projectsmainCtrl->computeRoiThresholds($pid, (float)$thresholds['target_roi_pct'], (int)$thresholds['critical_float_min_days'], false);

        $currentPur = (float)$live['pur_min'];
        $currentCde = (float)$live['cde_min'];

        // Live cost variance % — same total_variance figure
        // get_cost_variance_drivers already computes, expressed as a %
        // of the SAME planned-cost basis computeRoiThresholds uses (so
        // it's directly comparable to cost_variance_max_adverse_pct,
        // which was derived from that same basis).
        $varianceResult = $this->toolGetCostVarianceDrivers($db, ['project_name' => $projRow['Name'], 'scope' => 'project']);
        $totalVariance = isset($varianceResult['total_variance']) ? (float)$varianceResult['total_variance'] : 0.0;
        $plannedCostTotal = (float)$live['planned_cost_total'];
        $currentCostVarianceAdversePct = $plannedCostTotal > 0
            ? round(($totalVariance / $plannedCostTotal) * 100, 2)
            : 0.0;

        // Live minimum float on critical path activities.
        $minFloat = $db->createCommand(
            "SELECT MIN(float_duration) FROM scheduleactivities
             WHERE projectId=:pid AND status=0 AND critical_status='Yes'",
            [':pid' => $pid]
        )->queryScalar();
        $currentCriticalFloatDays = $minFloat !== null ? (int)$minFloat : 0;

        // Live Cash Conversion Cycle — reuses the Cashflow dashboard's
        // own already-built C2C average (_cfActualC2cCycle, the same
        // figure shown on the Cash-to-Cash Cycle dial). Per explicit
        // instruction: no new per-bill certification/submission/
        // collection date tracking is used here — just the existing
        // actual vs target C2C.
        $currentCccDays = round($projectsmainCtrl->cfActualC2cCycle($pid), 2);

        // Status classification: green = within tolerance, amber =
        // within 20% of breach, red = breached. "Within tolerance" means
        // current_value is at or above threshold for PUR/CDE (higher is
        // better), at or below threshold for cost_variance_adverse_pct
        // and critical_path_float_days is the OPPOSITE direction from
        // the other three: LOWER float is worse, so red/amber/green
        // follow current_value being at/above the threshold, same
        // "higher is better" polarity as PUR/CDE (a bigger float buffer
        // is safer).
        $classify = function ($current, $threshold, $higherIsBetter) {
            if ($threshold == 0) {
                // No meaningful tolerance band to breach against.
                return 'green';
            }
            $gap = $higherIsBetter ? ($current - $threshold) : ($threshold - $current);
            if ($gap >= 0) { return 'green'; }
            // Breached. Amber if within 20% of the threshold value, else red.
            $amberBand = abs($threshold) * 0.20;
            return (abs($gap) <= $amberBand) ? 'amber' : 'red';
        };

        // ccc_max_days threshold: read from the Cashflow dashboard's own
        // existing user-editable C2C target (cf_dashboard_targets,
        // metric_key='c2c_cycle') at the time the baseline was computed
        // — NOT derived from target_roi_pct math. If the stored
        // threshold is 0 (no target had been set when the baseline was
        // computed, or a project created before this column existed),
        // fall back to the CURRENT actual CCC so this driver reads as
        // "on target" rather than falsely red against a phantom 0-day
        // threshold, until a real target is set on the dial.
        $cccMaxDays = (int)$thresholds['ccc_max_days'];
        if ($cccMaxDays <= 0) {
            $cccMaxDays = (int)round($currentCccDays);
        }

        $purGap = round($currentPur - (float)$thresholds['pur_min'], 4);
        $cdeGap = round($currentCde - (float)$thresholds['cde_min'], 4);
        $costGap = round((float)$thresholds['cost_variance_max_adverse_pct'] - $currentCostVarianceAdversePct, 2);
        $floatGap = $currentCriticalFloatDays - (int)$thresholds['critical_float_min_days'];
        $cccGap = $cccMaxDays - $currentCccDays;

        $drivers = [
            [
                'driver' => 'PUR',
                'current_value' => round($currentPur, 4),
                'threshold' => round((float)$thresholds['pur_min'], 4),
                'status' => $classify($currentPur, (float)$thresholds['pur_min'], true),
                'gap' => $purGap,
            ],
            [
                'driver' => 'CDE',
                'current_value' => round($currentCde, 4),
                'threshold' => round((float)$thresholds['cde_min'], 4),
                'status' => $classify($currentCde, (float)$thresholds['cde_min'], true),
                'gap' => $cdeGap,
            ],
            [
                'driver' => 'cost_variance_adverse_pct',
                'current_value' => $currentCostVarianceAdversePct,
                'threshold' => round((float)$thresholds['cost_variance_max_adverse_pct'], 2),
                'status' => $classify($currentCostVarianceAdversePct, (float)$thresholds['cost_variance_max_adverse_pct'], false),
                'gap' => $costGap,
            ],
            [
                'driver' => 'critical_path_float_days',
                'current_value' => $currentCriticalFloatDays,
                'threshold' => (int)$thresholds['critical_float_min_days'],
                'status' => $classify($currentCriticalFloatDays, (int)$thresholds['critical_float_min_days'], true),
                'gap' => $floatGap,
            ],
            [
                'driver' => 'cash_conversion_cycle_days',
                'current_value' => $currentCccDays,
                'threshold' => $cccMaxDays,
                'status' => $classify($currentCccDays, $cccMaxDays, false),
                'gap' => $cccGap,
            ],
        ];

        $statusRank = ['green' => 0, 'amber' => 1, 'red' => 2];
        $overallStatus = 'green';
        foreach ($drivers as $d) {
            if ($statusRank[$d['status']] > $statusRank[$overallStatus]) { $overallStatus = $d['status']; }
        }

        // Projected ROI — LIVE Contribution Margin ÷ projected Investment
        // × 100, the SAME formula the Cashflow dashboard's own ROI dial
        // uses (see ProjectsmainController::actionCfroi), not the
        // profit÷revenue margin formula used to derive
        // cost_variance_max_adverse_pct's baseline (that baseline still
        // uses planned revenue/cost, since Contribution Margin doesn't
        // exist yet before any site activity — see
        // docs/dashboard-chatbot-roi-health-tool.md).
        //
        // Cost variance's effect on ROI is already fully reflected here
        // — Contribution Margin (Contract Income − actual Project
        // Expenditure) is itself an ACTUALS figure, so a cost overrun is
        // already baked in. It is NOT separately subtracted again (that
        // would double-count the same overrun) — cost_variance_adverse_pct
        // remains its own driver above purely as a diagnostic signal.
        //
        // CCC's effect: projected Investment = current Total Investment
        // scaled by (current CCC ÷ target CCC). A shorter cycle than
        // target shrinks the ratio below 1, so investment scales DOWN
        // (cash moving faster means less capital tied up) — and vice
        // versa for a longer cycle. Both current Contribution Margin and
        // current Total Investment are the Cashflow dashboard's own
        // live, ledger-driven figures (same as the dials), not
        // estimates.
        $currentContributionMargin = (float)$projectsmainCtrl->cfContributionMarginCurrent($pid);
        $currentTotalInvestment = (float)$projectsmainCtrl->cfNetInvestmentCurrent($pid);
        $projectedInvestment = ($currentCccDays > 0 && $cccMaxDays > 0)
            ? $currentTotalInvestment * ($currentCccDays / $cccMaxDays)
            : $currentTotalInvestment;
        $projectedRoiPct = $projectedInvestment > 0
            ? round(($currentContributionMargin / $projectedInvestment) * 100, 2)
            : 0.0;

        return [
            'status' => 'ok',
            'project_id' => $pid,
            'target_roi_pct' => round((float)$thresholds['target_roi_pct'], 2),
            'projected_roi_pct' => $projectedRoiPct,
            'overall_status' => $overallStatus,
            'drivers' => $drivers,
            'computed_at' => date('c'),
        ];
    }


    // =======================================================================
    // diagnose_productivity_gap — sits between check_roi_health (flags
    // which driver is out of tolerance) and recommend_corrective_action
    // (matches root_cause against corrective_action_rules). Given a
    // project_id, activity_id, and the failing_driver already identified
    // by check_roi_health, determines the root_cause tag via
    // deterministic PHP thresholds against data already computed
    // elsewhere in the app — no new data sources, no LLM inference.
    //
    // root_cause taxonomy (must match corrective_action_rules.root_cause_pattern
    // values exactly — see docs/dashboard-chatbot-corrective-action-tool.md):
    //   PUR / CDE  -> crew_below_plan | capacity_underutilised
    //   cost_variance -> price_variance | usage_variance
    //   critical_float -> predecessor_slippage | no_active_predecessor
    //
    // PUR/CDE root cause: uses _buildKpi()'s existing productivity ratio
    // (actual_productivity/target_productivity) and capacity utilisation
    // (cap_used/cap_max) — NOT a headcount comparison against
    // scheduleactivities.resource_units, because resource_units is a
    // productivity multiplier, not a directly-comparable headcount unit
    // against schedule_resource_report_log's reported quantities, and
    // there's no real report data locally to validate that mapping.
    // Low productivity ratio + HIGH capacity utilisation (hours were
    // worked, output still fell short) -> crew_below_plan (undersized
    // crew). Low capacity utilisation (hours weren't used) ->
    // capacity_underutilised, whether PUR or CDE was the failing driver
    // — same underlying signal either way, deliberately not force-fit
    // into the spec PDF's "crew_oversized" label for CDE, since CDE here
    // is defined as cap_used/cap_max (locked in check_roi_health) and a
    // LOW value means capacity was under-used, not over-deployed.
    //
    // cost_variance root cause: reuses toolGetCostVarianceDrivers()
    // (scope=activity) rather than re-deriving price/usage variance —
    // whichever of the two has the larger absolute magnitude across the
    // activity's resources is the root cause.
    //
    // critical_float root cause: walks activity_relations for this
    // activity's precedent_activity rows, finds whichever predecessor's
    // actual/projected finish is latest relative to ITS OWN planned
    // finish (i.e. the predecessor causing the delay, not just the one
    // with the least float) -> predecessor_slippage. If no active
    // predecessor relation exists, returns no_active_predecessor rather
    // than guessing.
    private function toolDiagnoseProductivityGap($db, $input)
    {
        $pid = (int)($input['project_id'] ?? 0);
        $actid = (int)($input['activity_id'] ?? 0);
        $failingDriver = strtoupper(trim($input['failing_driver'] ?? ''));

        if ($actid <= 0) {
            return ['status' => 'no_data', 'reason' => 'activity_id is required.'];
        }
        if (!in_array($failingDriver, ['PUR', 'CDE', 'COST_VARIANCE', 'CRITICAL_FLOAT'], true)) {
            return ['status' => 'no_data', 'reason' => 'failing_driver must be one of PUR, CDE, cost_variance, critical_float.'];
        }

        $act = $db->createCommand(
            "SELECT sa.id, sa.name, sa.projectId AS pid, p.Name AS project_name
             FROM scheduleactivities sa
             JOIN projects p ON p.Project_Id=sa.projectId AND p.Status=0
             WHERE sa.id=:aid" . ($pid > 0 ? " AND sa.projectId=:pid" : ""),
            $pid > 0 ? [':aid' => $actid, ':pid' => $pid] : [':aid' => $actid]
        )->queryOne();
        if (!$act) {
            return ['status' => 'no_data', 'reason' => "No active activity found with activity_id {$actid}."];
        }
        $pid = (int)$act['pid'];

        $projectsmainCtrl = new \app\controllers\ProjectsmainController('projectsmain', Yii::$app);
        $kpi = $projectsmainCtrl->buildKpiForActivity($actid, $pid);
        if (!$kpi) {
            return ['status' => 'no_data', 'reason' => "No KPI data available for activity \"{$act['name']}\"."];
        }

        $rootCause = null;
        $evidence = [];

        if ($failingDriver === 'PUR' || $failingDriver === 'CDE') {
            $capMax = (float)$kpi['cap_max'];
            $capUsed = (float)$kpi['cap_used'];
            $capacityUtilisation = $capMax > 0 ? round($capUsed / $capMax, 4) : 0.0;

            $productivityRatio = ((float)$kpi['target_productivity'] > 0 && (float)$kpi['actual_productivity'] > 0)
                ? round((float)$kpi['actual_productivity'] / (float)$kpi['target_productivity'], 4) : null;
            $cycleTimeRatio = ((float)$kpi['actual_cycle_time'] > 0 && (float)$kpi['target_cycle_time'] > 0)
                ? round((float)$kpi['target_cycle_time'] / (float)$kpi['actual_cycle_time'], 4) : null;

            $evidence = [
                'capacity_utilisation' => $capacityUtilisation,
                'cap_used' => $capUsed,
                'cap_max' => $capMax,
                'productivity_ratio' => $productivityRatio,
                'cycle_time_ratio' => $cycleTimeRatio,
                'target_productivity' => (float)$kpi['target_productivity'],
                'actual_productivity' => (float)$kpi['actual_productivity'],
            ];

            // High utilisation threshold: 0.85, same amber-band convention
            // used elsewhere in this tool chain (check_roi_health's 20%
            // amber band). Hours were substantially worked but output
            // still fell short of target -> undersized crew, not idle time.
            $rootCause = ($capacityUtilisation >= 0.85) ? 'crew_below_plan' : 'capacity_underutilised';

        } elseif ($failingDriver === 'COST_VARIANCE') {
            $varianceResult = $this->toolGetCostVarianceDrivers($db, [
                'project_name' => $act['project_name'],
                'scope' => 'activity',
                'activity_name' => $act['name'],
            ]);
            if (isset($varianceResult['status']) && $varianceResult['status'] !== 'ok') {
                return ['status' => 'no_data', 'reason' => "No cost variance data available for activity \"{$act['name']}\"."];
            }
            $totalPriceVar = (float)($varianceResult['total_price_variance'] ?? 0);
            $totalUsageVar = (float)($varianceResult['total_usage_variance'] ?? 0);

            $evidence = [
                'total_price_variance' => $totalPriceVar,
                'total_usage_variance' => $totalUsageVar,
                'drivers' => $varianceResult['drivers'] ?? [],
            ];

            $rootCause = (abs($totalPriceVar) >= abs($totalUsageVar)) ? 'price_variance' : 'usage_variance';

        } elseif ($failingDriver === 'CRITICAL_FLOAT') {
            $predecessors = $db->createCommand(
                "SELECT ar.precedent_activity, ar.lag_days, sa.name,
                        sa.end_date AS planned_end_date, sa.actual_end_date,
                        sa.completed_status
                 FROM activity_relations ar
                 JOIN scheduleactivities sa ON sa.id = ar.precedent_activity
                 WHERE ar.dependent_activity=:aid AND ar.status=0",
                [':aid' => $actid]
            )->queryAll();

            if (empty($predecessors)) {
                $rootCause = 'no_active_predecessor';
                $evidence = ['predecessors' => []];
            } else {
                // The predecessor causing the delay is the one whose own
                // finish (actual if completed, else today if it's running
                // past its planned end) has slipped furthest past ITS OWN
                // planned end_date — not simply the one with the latest
                // end_date overall.
                $worst = null;
                $worstSlipDays = -PHP_INT_MAX;
                $predEvidence = [];
                foreach ($predecessors as $p) {
                    $plannedEnd = $p['planned_end_date'];
                    $actualEnd = $p['actual_end_date'];
                    $completed = (int)$p['completed_status'] === 1;
                    $referenceEnd = $completed && $actualEnd && $actualEnd !== '0000-00-00'
                        ? $actualEnd
                        : date('Y-m-d');
                    $slipDays = ($plannedEnd && $plannedEnd !== '0000-00-00')
                        ? (int)round((strtotime($referenceEnd) - strtotime($plannedEnd)) / 86400)
                        : 0;
                    $predEvidence[] = [
                        'activity_id' => (int)$p['precedent_activity'],
                        'name' => $p['name'],
                        'planned_end_date' => $plannedEnd,
                        'reference_end_date' => $referenceEnd,
                        'completed' => $completed,
                        'lag_days' => (int)$p['lag_days'],
                        'slip_days' => $slipDays,
                    ];
                    if ($slipDays > $worstSlipDays) {
                        $worstSlipDays = $slipDays;
                        $worst = $p;
                    }
                }
                $evidence = ['predecessors' => $predEvidence];
                $rootCause = ($worst && $worstSlipDays > 0) ? 'predecessor_slippage' : 'no_active_predecessor';
                if ($rootCause === 'predecessor_slippage') {
                    $evidence['culprit_activity_id'] = (int)$worst['precedent_activity'];
                    $evidence['culprit_activity_name'] = $worst['name'];
                    $evidence['culprit_slip_days'] = $worstSlipDays;
                }
            }
        }

        return [
            'status' => 'ok',
            'project_id' => $pid,
            'activity_id' => $actid,
            'activity_name' => $act['name'],
            'failing_driver' => $failingDriver,
            'root_cause' => $rootCause,
            'evidence' => $evidence,
            'confidence' => 'computed',
            'computed_at' => date('c'),
        ];
    }

    // =======================================================================
    // recommend_corrective_action — see
    // docs/dashboard-chatbot-corrective-action-tool.md for the full spec.
    // Closes the loop after check_roi_health flags a driver and
    // diagnose_productivity_gap identifies root_cause. Matches root_cause
    // against corrective_action_rules (data-driven, not hardcoded
    // if/else — see sql/corrective_action_rules.sql), then computes a
    // PHP-only projected impact per candidate action. Does NOT write
    // anything — options + numbers only, execution stays a separate
    // human-in-loop action per the spec's "what happens after".
    //
    // new_projected_roi_pct: re-runs the FULL check_roi_health reverse
    // formula per option (via the shared _projectedRoiForCostDelta()
    // helper, Contribution Margin ÷ Investment — same as
    // toolCheckRoiHealth), not a local approximation — confirmed choice,
    // for consistency with check_roi_health's number everywhere else in
    // the app.
    //
    // mobilize_additional_crew / reduce_crew_deployment: modelled as a
    // productivity_uplift_pct / reduction_pct input rather than a literal
    // worker headcount. pricing_estimate_resources_new.no_of_workers has
    // no real local data to confirm its semantics match a literal
    // "current crew size" — rate (cost per unit of work) is unambiguous
    // and reliable, so cost impact is derived from rate × labour spend
    // scaling, and duration impact from _buildKpi()'s already-proven
    // actual_productivity, not from a headcount delta.
    //
    // resequence_activity: checks the IMMEDIATE successor only (not the
    // full downstream chain) — confirmed scope for this first build.
    private function toolRecommendCorrectiveAction($db, $input)
    {
        $pid = (int)($input['project_id'] ?? 0);
        $actid = (int)($input['activity_id'] ?? 0);
        $failingDriver = strtoupper(trim($input['failing_driver'] ?? ''));
        $diagnosis = $input['diagnosis'] ?? null;

        if ($actid <= 0 || !is_array($diagnosis) || empty($diagnosis['root_cause'])) {
            return ['status' => 'no_data', 'reason' => 'activity_id and a diagnosis object (the output of diagnose_productivity_gap) are required.'];
        }
        $rootCause = $diagnosis['root_cause'];

        $act = $db->createCommand(
            "SELECT sa.id, sa.name, sa.projectId AS pid, sa.quantity, sa.unit, sa.duration,
                    sa.old_duration, sa.end_date, sa.start_date, sa.float_duration, sa.critical_status,
                    p.Name AS project_name
             FROM scheduleactivities sa
             JOIN projects p ON p.Project_Id=sa.projectId AND p.Status=0
             WHERE sa.id=:aid" . ($pid > 0 ? " AND sa.projectId=:pid" : ""),
            $pid > 0 ? [':aid' => $actid, ':pid' => $pid] : [':aid' => $actid]
        )->queryOne();
        if (!$act) {
            return ['status' => 'no_data', 'reason' => "No active activity found with activity_id {$actid}."];
        }
        $pid = (int)$act['pid'];

        // Rule matching (PHP, data-driven — see corrective_action_rules).
        $rules = $db->createCommand(
            "SELECT candidate_action_type, description FROM corrective_action_rules
             WHERE failing_driver=:fd AND root_cause_pattern=:rc AND status=1",
            [':fd' => $failingDriver, ':rc' => $rootCause]
        )->queryAll();

        if (empty($rules)) {
            return [
                'status' => 'ok',
                'project_id' => $pid,
                'activity_id' => $actid,
                'failing_driver' => $failingDriver,
                'root_cause' => $rootCause,
                'options' => [],
                'no_matching_rule' => true,
                'computed_at' => date('c'),
            ];
        }

        // ROI basis for new_projected_roi_pct — SAME formula and SAME
        // live figures as check_roi_health (Contribution Margin ÷
        // Investment, not planned revenue/cost), so an option's
        // projected ROI is directly comparable to the project's current
        // projected_roi_pct. A resource/schedule action here changes
        // future Project Expenditure (and therefore Contribution
        // Margin), not payment timing — Investment is held at its
        // current live value for these projections (CCC/Investment
        // scaling is check_roi_health's own concern, not a corrective
        // action's).
        $projectsmainCtrl = new \app\controllers\ProjectsmainController('projectsmain', Yii::$app);
        $currentContributionMargin = (float)$projectsmainCtrl->cfContributionMarginCurrent($pid);
        $currentTotalInvestment = (float)$projectsmainCtrl->cfNetInvestmentCurrent($pid);

        $kpi = $projectsmainCtrl->buildKpiForActivity($actid, $pid);

        // Activity's current total labour spend rate (rupees per unit of
        // work) — reliable regardless of no_of_workers' exact semantics,
        // used to scale cost impact for crew-size actions.
        $labourRatePerUnit = (float)($db->createCommand(
            "SELECT SUM(pern.rate * pern.quantity) FROM pricing_estimate_resources_new pern
             WHERE pern.activity_id=:aid AND pern.project_id=:pid AND pern.resourcetype_Id=1 AND pern.pricing_status=0",
            [':aid' => $actid, ':pid' => $pid]
        )->queryScalar() ?: 0);

        $options = [];
        foreach ($rules as $rule) {
            $actionType = $rule['candidate_action_type'];
            switch ($actionType) {
                case 'mobilize_additional_crew':
                    $options[] = $this->_impactMobilizeAdditionalCrew($act, $kpi, $labourRatePerUnit, $rule['description'], $currentContributionMargin, $currentTotalInvestment);
                    break;
                case 'resequence_activity':
                    $options[] = $this->_impactResequenceActivity($db, $act, $kpi, $rule['description'], $currentContributionMargin, $currentTotalInvestment);
                    break;
                case 'reduce_crew_deployment':
                    $options[] = $this->_impactReduceCrewDeployment($act, $kpi, $labourRatePerUnit, $rule['description'], $currentContributionMargin, $currentTotalInvestment);
                    break;
                default:
                    // Process actions (flag_procurement_review,
                    // material_yield_review, expedite_predecessor,
                    // investigate_reporting_gap) don't have a clean
                    // forward-computed number — per spec, return null
                    // rather than fabricate one.
                    $options[] = [
                        'action_type' => $actionType,
                        'description' => $rule['description'],
                        'projected_impact' => null,
                        'confidence' => 'process_action_no_forecast',
                    ];
            }
        }

        return [
            'project_id' => $pid,
            'activity_id' => $actid,
            'activity_name' => $act['name'],
            'failing_driver' => $failingDriver,
            'root_cause' => $rootCause,
            'options' => $options,
            'no_matching_rule' => false,
            'status' => 'ok',
            'computed_at' => date('c'),
        ];
    }

    // Cost impact of a candidate action expressed as rupees, projected
    // through the SAME Contribution Margin ÷ Investment formula
    // check_roi_health uses (see toolCheckRoiHealth's projected_roi_pct
    // comment). $costDeltaRupees is positive for an INCREASE in project
    // cost (e.g. added crew — reduces Contribution Margin, since it
    // raises Project Expenditure), negative for a saving (e.g. reduced
    // crew — increases Contribution Margin). Investment is held at its
    // current live value — these are resource/schedule actions, not
    // payment-timing actions, so they don't move the Cash Conversion
    // Cycle (that's check_roi_health's own concern via ccc_max_days).
    private function _projectedRoiForCostDelta($currentContributionMargin, $currentTotalInvestment, $costDeltaRupees)
    {
        $newContributionMargin = $currentContributionMargin - $costDeltaRupees;
        if ($currentTotalInvestment <= 0) return 0.0;
        return round(($newContributionMargin / $currentTotalInvestment) * 100, 2);
    }

    private function _impactMobilizeAdditionalCrew($act, $kpi, $labourRatePerUnit, $description, $currentContributionMargin, $currentTotalInvestment)
    {
        $upliftPct = 25.0; // default proposed uplift — a starting point for the LLM/user to narrate and adjust, not a locked parameter
        if (!$kpi || (float)$kpi['actual_productivity'] <= 0 || (float)$kpi['target_qty'] <= 0) {
            return [
                'action_type' => 'mobilize_additional_crew',
                'description' => $description,
                'projected_impact' => null,
                'confidence' => 'insufficient_data',
            ];
        }
        $remainingQty = max(0, (float)$kpi['target_qty'] - (float)$kpi['actual_qty']);
        $currentDailyRate = (float)$kpi['actual_productivity'];
        $newDailyRate = $currentDailyRate * (1 + $upliftPct / 100);

        $oldRemainingDuration = $currentDailyRate > 0 ? $remainingQty / $currentDailyRate : 0;
        $newRemainingDuration = $newDailyRate > 0 ? $remainingQty / $newDailyRate : 0;
        $floatRecoveredDays = (int)round($oldRemainingDuration - $newRemainingDuration);

        // Additional labour cost = the extra spend rate (uplift % of
        // current per-unit labour rate) applied across the remaining
        // quantity of work.
        $additionalCostRupees = round($labourRatePerUnit * ($upliftPct / 100) * ($remainingQty / max(1, (float)$kpi['target_qty'])), 2);

        $newProjectedRoiPct = $this->_projectedRoiForCostDelta($currentContributionMargin, $currentTotalInvestment, $additionalCostRupees);

        return [
            'action_type' => 'mobilize_additional_crew',
            'description' => $description . " (modelled as a {$upliftPct}% productivity uplift)",
            'projected_impact' => [
                'productivity_uplift_pct' => $upliftPct,
                'float_recovered_days' => $floatRecoveredDays,
                'additional_cost_inr' => $additionalCostRupees,
                'new_projected_roi_pct' => $newProjectedRoiPct,
            ],
            'confidence' => 'computed',
        ];
    }

    private function _impactReduceCrewDeployment($act, $kpi, $labourRatePerUnit, $description, $currentContributionMargin, $currentTotalInvestment)
    {
        $reductionPct = 25.0; // default proposed reduction — starting point, not locked
        if (!$kpi || (float)$kpi['actual_productivity'] <= 0 || (float)$kpi['target_qty'] <= 0) {
            return [
                'action_type' => 'reduce_crew_deployment',
                'description' => $description,
                'projected_impact' => null,
                'confidence' => 'insufficient_data',
            ];
        }
        $remainingQty = max(0, (float)$kpi['target_qty'] - (float)$kpi['actual_qty']);
        $currentDailyRate = (float)$kpi['actual_productivity'];
        $newDailyRate = $currentDailyRate * (1 - $reductionPct / 100);

        $newRemainingDuration = $newDailyRate > 0 ? (int)ceil($remainingQty / $newDailyRate) : null;
        $plannedEnd = $act['end_date'] ?? null;
        $meetsCompletionDate = null;
        if ($newRemainingDuration !== null && $plannedEnd && $plannedEnd !== '0000-00-00') {
            $projectedFinish = strtotime(date('Y-m-d') . " +{$newRemainingDuration} days");
            $meetsCompletionDate = $projectedFinish <= strtotime($plannedEnd);
        }

        $costSavingRupees = round($labourRatePerUnit * ($reductionPct / 100) * ($remainingQty / max(1, (float)$kpi['target_qty'])), 2);

        $newProjectedRoiPct = $this->_projectedRoiForCostDelta($currentContributionMargin, $currentTotalInvestment, -$costSavingRupees);

        return [
            'action_type' => 'reduce_crew_deployment',
            'description' => $description . " (modelled as a {$reductionPct}% deployment reduction)",
            'projected_impact' => [
                'deployment_reduction_pct' => $reductionPct,
                'cost_saving_inr' => $costSavingRupees,
                'meets_required_completion_date' => $meetsCompletionDate,
                'new_projected_roi_pct' => $newProjectedRoiPct,
            ],
            'confidence' => 'computed',
        ];
    }

    private function _impactResequenceActivity($db, $act, $kpi, $description, $currentContributionMargin, $currentTotalInvestment)
    {
        $actid = (int)$act['id'];
        $shiftDays = max(1, (int)($kpi['start_delay'] ?? 0)) ?: 3; // default proposed shift if no computed delay exists

        // Immediate successor only (confirmed scope) — the activities
        // this one directly precedes.
        $successors = $db->createCommand(
            "SELECT ar.dependent_activity, ar.lag_days, sa.name, sa.float_duration
             FROM activity_relations ar
             JOIN scheduleactivities sa ON sa.id = ar.dependent_activity
             WHERE ar.precedent_activity=:aid AND ar.status=0",
            [':aid' => $actid]
        )->queryAll();

        if (empty($successors)) {
            return [
                'action_type' => 'resequence_activity',
                'description' => $description,
                'projected_impact' => null,
                'confidence' => 'insufficient_data',
            ];
        }

        // Worst-case (least remaining float after the shift) among the
        // immediate successors — if shifting this activity would push
        // any successor's float negative, that's the binding constraint.
        $worstSuccessor = null;
        $worstNewFloat = PHP_INT_MAX;
        foreach ($successors as $s) {
            $currentFloat = (int)$s['float_duration'];
            $newFloat = $currentFloat - $shiftDays;
            if ($newFloat < $worstNewFloat) {
                $worstNewFloat = $newFloat;
                $worstSuccessor = $s;
            }
        }

        // No cost impact — resequencing doesn't add resources, it just
        // consumes float. new_projected_roi_pct is unchanged from the
        // current basis (cost delta = 0).
        $newProjectedRoiPct = $this->_projectedRoiForCostDelta($currentContributionMargin, $currentTotalInvestment, 0);

        return [
            'action_type' => 'resequence_activity',
            'description' => $description . " (modelled as a {$shiftDays}-day shift)",
            'projected_impact' => [
                'shift_days' => $shiftDays,
                'float_recovered_days' => $shiftDays,
                'additional_cost_inr' => 0,
                'downstream_risk' => "Immediate successor \"{$worstSuccessor['name']}\" float reduced from {$worstSuccessor['float_duration']} to {$worstNewFloat} days",
                'downstream_float_negative' => $worstNewFloat < 0,
                'new_projected_roi_pct' => $newProjectedRoiPct,
            ],
            'confidence' => 'computed',
        ];
    }

    // Helper: resolve schedule activity IDs for a set of IOW IDs
    private function _schedIdsForIows($db, $pid, array $iowIds)
    {
        if (empty($iowIds)) return [];
        $wanRows = $db->createCommand(
            "SELECT wan.id AS wan_id FROM workgroup_activities_new wan
             WHERE wan.wbs_id IN (" . implode(',', array_map('intval', $iowIds)) . ")
             AND wan.project_Id=:pid AND wan.pricing_status=0",
            [':pid' => $pid]
        )->queryAll();
        $wanIds = array_column($wanRows, 'wan_id');
        if (empty($wanIds)) return [];
        $schedRows = $db->createCommand(
            "SELECT id FROM scheduleactivities WHERE activity_id IN (" . implode(',', array_map('intval', $wanIds)) . ")
             AND projectId=:pid AND status=0",
            [':pid' => $pid]
        )->queryAll();
        return array_column($schedRows, 'id');
    }

    // =======================================================================
    // Tool definitions
    // =======================================================================
    private function toolDefinitions()
    {
        return [
            [
                'name'        => 'get_project_costs',
                'description' => 'Returns project-level cost summary: estimated cost, actual cost, difference, ECWD, ACWD. Use for "how much has been spent on X project", "what is the total cost of Y project", overall budget questions.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['project_name' => ['type' => 'string']],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_group_costs',
                'description' => 'Returns cost breakdown by group (top-level WBS grouping) for a project. Optionally filter to a specific group. Use when the user asks about cost by group or wants a cost breakdown at group level.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string'],
                        'group_name'   => ['type' => 'string', 'description' => 'Optional: partial group name to filter to one group.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_iow_costs',
                'description' => 'Returns cost breakdown by IOW (Item of Work) for a project. Optionally filter to a specific IOW. Use when the user asks about cost by IOW or work package.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string'],
                        'iow_name'     => ['type' => 'string', 'description' => 'Optional: partial IOW name to filter.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_activity_costs',
                'description' => 'Returns the cost dashboard activity table: estimated unit cost, quantity done, estimated cost, actual cost, difference for each activity. Optionally filter to one activity by partial name. Use for "show me cost of all activities" or "what is the estimated cost of drain clearing".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string', 'description' => 'Optional: partial activity name to filter to one activity.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_activity_unit_cost',
                'description' => 'Returns the estimated and actual unit cost of a single activity (cost per one unit of output, e.g. cost per metre of drain). Use when the user asks "what is the unit cost of [activity]" or "cost per metre/cum/nos of [activity]".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string'],
                    ],
                    'required' => ['project_name', 'activity_name'],
                ],
            ],
            [
                'name'        => 'get_cost_components',
                'description' => 'Components of the project cost and their share of the contract value: Materials (materials, purchased inputs, consumables), Labour (sub-contractors, direct labour), Equipment (leased and owned), Overhead (support resources = project overhead and general expenses), Investments, and Profit (contract value minus estimated cost). Use for "what are the cost components", "cost breakdown in %", "how much is labour / material / overhead", "what is the profit margin".',
                'input_schema' => ['type' => 'object', 'properties' => ['project_name' => ['type' => 'string']], 'required' => []],
            ],
            [
                'name'        => 'get_resource_rates',
                'description' => 'RESOURCE unit cost from the Project Estimate Resource View: for each resource (steel rods, cement, a crane, a labour gang...) its unit, estimated rate per resource unit, ACTUAL average rate of what has been procured up to today (GRN receipts at PO rates; sub-contractors from measurement books), total quantity and amount over the whole project, and the activities it is used in. Use for "what is the unit cost / rate of steel rods", "rate of cement", "cost of diesel per litre" - any question about a RESOURCE rather than an activity. Not for activity unit cost (use get_activity_costs / get_activity_unit_cost).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'resource_name' => ['type' => 'string', 'description' => 'Optional: part of the resource name, e.g. "steel" or "cement". Leave empty for all resources.'],
                        'resource_type' => ['type' => 'string', 'description' => 'Optional: part of the resource type, e.g. "Material", "Plant", "Labour".'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name'        => 'get_resource_unit_cost',
                'description' => 'Returns the estimated unit cost vs actual unit cost for each resource within ONE activity (use get_resource_rates for a resource\'s rate across the project). Use when the user asks "what is the rate of reinforcement in drain clearing", "actual vs estimated rate of cement", "unit cost of [resource] in [activity]".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string'],
                        'resource_name' => ['type' => 'string', 'description' => 'Optional: partial resource name to filter to specific resources.'],
                    ],
                    'required' => ['project_name', 'activity_name'],
                ],
            ],
            [
                'name'        => 'get_resource_consumption',
                'description' => 'Returns planned vs actual consumption per resource for an activity (quantity of resource used per unit of activity output). Use when the user asks "how much cement per metre", "actual consumption of reinforcement", "planned vs actual usage of [resource]".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string'],
                        'resource_name' => ['type' => 'string', 'description' => 'Optional: filter to a specific resource.'],
                    ],
                    'required' => ['project_name', 'activity_name'],
                ],
            ],
            [
                'name'        => 'get_resource_cost_by_type',
                'description' => 'Returns estimated vs actual cost grouped by resource type (Material, Labour, Plant, Subcontractor etc.) for an activity. Use when the user asks "how much of the cost is material vs labour", "cost breakdown by type for [activity]", "what is the material cost of [activity]".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string'],
                    ],
                    'required' => ['project_name', 'activity_name'],
                ],
            ],
            [
                'name'        => 'get_projects',
                'description' => 'Returns the list of all active projects with contract value, client, location, start and end dates.',
                'input_schema' => ['type' => 'object', 'properties' => (object)[], 'required' => []],
            ],
            [
                'name'        => 'get_activity_kpi',
                'description' => 'Returns production KPIs for a single schedule activity: planned vs actual quantity, progress %, production rates, cycle times, tasks, cause-of-delay breakdown.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string'],
                    ],
                    'required' => ['activity_name'],
                ],
            ],
            [
                'name'        => 'get_schedule_activities',
                'description' => 'Returns list of schedule activities with dates, quantities, progress %, delay status. Filter: all, critical, delayed, completed, ongoing.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string'],
                        'filter'       => ['type' => 'string', 'enum' => ['all','critical','delayed','completed','ongoing']],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_materials',
                'description' => 'Returns materials received (GRN) and purchase orders for a project.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'material_name' => ['type' => 'string', 'description' => 'Optional filter by material name.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_stock',
                'description' => 'Returns material stock position at site: total quantity received via GRN.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'material_name' => ['type' => 'string', 'description' => 'Optional filter.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_project_estimate',
                'description' => 'Returns the total estimated cost (full BOQ/budget) and contract margin. Use when the user asks about total budget or profitability.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['project_name' => ['type' => 'string']],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_work_orders_and_mb',
                'description' => 'Returns work orders and measurement book entries for a project, showing subcontractor scope, quantities, and amounts certified.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'activity_name' => ['type' => 'string', 'description' => 'Optional filter by activity.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_project_schedule_summary',
                'description' => 'Returns schedule health: progress %, planned vs actual, critical activities, delays, forecast completion.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['project_name' => ['type' => 'string']],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'get_cashflow_dashboard',
                'description' => 'Current figures of EVERY panel on the Project Management / Cashflow dashboard for the user\'s selected project (Value Drivers: project duration, project cost, project resources; Cash-to-Cash: bank, bills receivable, advances and deposits, cash-to-cash cycle, work in progress, total investment; Earnings: contract income, net working capital, cashflow from project, project expenditure, current liabilities, capital efficiency, contribution margin, current assets, ROI) with their targets and settings. Use for any dashboard, cash flow, investment, ROI, capital efficiency, margin or overdraft question.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'get_cashflow_cycles',
                'description' => 'Cycle-by-cycle projection behind the dashboard for the selected project: per billing cycle the planned cost, planned billing, bills receivable at cost, work after the bill date, and the projected bank balance / Total Investment; plus the activities of the current cycle (the Project Cost popup). Use for questions about a particular cycle or month, the peak overdraft or investment, or how cash flow develops over time.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'what_if',
                'description' => 'What-if calculator for the selected project: changes one or more levers (in days) and returns the projected ROI % a year, Capital Efficiency a year, Average Investment, cost, margin, project days and lowest bank balance before and after. Straight-line estimate on the same basis as the Capital Efficiency and ROI targets. Use for any "what if" / "how much would ROI improve" / optimisation question about supplier credit, collection, billing cycle or duration. Also returns spend per day and how many materials have credit period / lead time / lot size entered.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'credit_days'        => ['type' => 'number', 'description' => 'Extra days of supplier credit on materials (Materials, Purchased Inputs, Consumables). Negative = pay sooner.'],
                        'subcon_credit_days' => ['type' => 'number', 'description' => 'Extra days before sub-contractor bills are paid.'],
                        'collection_days'    => ['type' => 'number', 'description' => 'Change in days the client takes to pay. Negative = pays sooner.'],
                        'billing_days'       => ['type' => 'number', 'description' => 'Change in billing cycle length in days. Negative = bill more often.'],
                        'duration_days'      => ['type' => 'number', 'description' => 'Change in project duration in days. Negative = finish earlier (time-based overhead saved).'],
                    ],
                ],
            ],
            [
                'name'        => 'get_suggestions',
                'description' => 'Top 3 suggestions to raise ROI and Capital Efficiency and cut investment / overdraft for the selected project (supplier credit, sub-contractor credit, client payment days, billing cycle, duration), each with its effect, plus missing procurement data. Use when the user asks for suggestions, advice, or how to improve the project.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'query_database',
                'description' => 'Executes a raw SELECT query. Use ONLY when no other tool covers the question.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'sql'    => ['type' => 'string'],
                        'reason' => ['type' => 'string', 'description' => 'Why no other tool covers this.'],
                    ],
                    'required' => ['sql', 'reason'],
                ],
            ],
            [
                'name'        => 'get_cost_variance_drivers',
                'description' => 'Breaks down cost variance into price variance (rate/procurement issue) and usage variance (quantity/execution issue) per resource. Use when the user asks why cost is over/under budget, what is driving the overrun, which resources are most expensive, or wants a variance breakdown. scope can be "project", "group", "iow", or "activity". top_n limits to the N biggest drivers.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name'  => ['type' => 'string'],
                        'scope'         => ['type' => 'string', 'enum' => ['project', 'group', 'iow', 'activity'], 'description' => 'Level to analyse: project=all activities, group=one group, iow=one IOW, activity=one activity.'],
                        'group_name'    => ['type' => 'string', 'description' => 'Required when scope=group.'],
                        'iow_name'      => ['type' => 'string', 'description' => 'Required when scope=iow.'],
                        'activity_name' => ['type' => 'string', 'description' => 'Required when scope=activity.'],
                        'top_n'         => ['type' => 'integer', 'description' => 'Optional: return only the top N resources by absolute variance.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'check_roi_health',
                'description' => 'Checks whether a project is currently on track to hit its target ROI, and flags which specific driver (PUR, CDE, cost variance, or critical path float) is out of tolerance. Use when the user asks how a project is tracking against its ROI target, whether ROI is at risk, or which driver is causing an ROI shortfall. This does NOT diagnose root cause — only flags status per driver (green/amber/red) and a PHP-computed projected ROI %. If a driver is red or amber, follow up with get_cost_variance_drivers (for cost_variance_adverse_pct) or diagnose_productivity_gap (for PUR/CDE) to explain why. Requires roi_target_thresholds to already exist for the project (built via compute_roi_thresholds) — if missing, this tool will say so rather than inventing thresholds.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string'],
                        'project_id'   => ['type' => 'integer', 'description' => 'Alternative to project_name if already known.'],
                    ],
                    'required' => ['project_name'],
                ],
            ],
            [
                'name'        => 'diagnose_productivity_gap',
                'description' => 'Given a specific activity and a failing driver already identified by check_roi_health (PUR, CDE, cost_variance, or critical_float), determines the PHP-computed root cause: crew_below_plan or capacity_underutilised (for PUR/CDE), price_variance or usage_variance (for cost_variance), or predecessor_slippage / no_active_predecessor (for critical_float). Use this AFTER check_roi_health has flagged a driver as amber/red, to explain WHY — never guess a root cause yourself. The result is the required input to recommend_corrective_action (pass this tool\'s entire output as the diagnosis argument).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id'     => ['type' => 'integer'],
                        'activity_id'    => ['type' => 'integer', 'description' => 'The schedule activity to diagnose. Use get_activity_kpi or get_schedule_activities first if you only have an activity name.'],
                        'failing_driver' => ['type' => 'string', 'enum' => ['PUR', 'CDE', 'cost_variance', 'critical_float']],
                    ],
                    'required' => ['activity_id', 'failing_driver'],
                ],
            ],
            [
                'name'        => 'recommend_corrective_action',
                'description' => 'Given a diagnosis from diagnose_productivity_gap, matches the root cause against corrective_action_rules and returns ranked candidate actions with PHP-computed projected impact (float recovered, additional/saved cost, new projected ROI %). Use this AFTER diagnose_productivity_gap has run — pass its entire output as the diagnosis argument, unchanged. This tool does NOT decide or execute anything — it only returns options for the user to review. If no rule matches the diagnosed root cause, no_matching_rule will be true and options will be empty — say so plainly, do not invent an action. Some options are process actions (e.g. flag_procurement_review) with projected_impact: null — narrate those as-is, never estimate a number for them.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id'     => ['type' => 'integer'],
                        'activity_id'    => ['type' => 'integer'],
                        'failing_driver' => ['type' => 'string', 'enum' => ['PUR', 'CDE', 'cost_variance', 'critical_float']],
                        'diagnosis'      => ['type' => 'object', 'description' => 'The complete, unmodified output object returned by diagnose_productivity_gap.'],
                    ],
                    'required' => ['activity_id', 'failing_driver', 'diagnosis'],
                ],
            ],
        ];
    }

    // =======================================================================
    // Tool dispatcher
    // =======================================================================
    private function executeTool($name, $input)
    {
        $db = Yii::$app->db;
        switch ($name) {
            case 'get_project_costs':         return $this->toolGetProjectCosts($db, $input);
            case 'get_group_costs':           return $this->toolGetGroupCosts($db, $input);
            case 'get_iow_costs':             return $this->toolGetIowCosts($db, $input);
            case 'get_activity_costs':        return $this->toolGetActivityCosts($db, $input);
            case 'get_activity_unit_cost':    return $this->toolGetActivityUnitCost($db, $input);
            case 'get_cost_components':       return $this->toolGetCostComponents($db, $input);
            case 'get_resource_rates':        return $this->toolGetResourceRates($db, $input);
            case 'get_resource_unit_cost':    return $this->toolGetResourceUnitCost($db, $input);
            case 'get_resource_consumption':  return $this->toolGetResourceConsumption($db, $input);
            case 'get_resource_cost_by_type': return $this->toolGetResourceCostByType($db, $input);
            case 'get_projects':              return $this->toolGetProjects($db);
            case 'get_activity_kpi':          return $this->toolGetActivityKpi($db, $input);
            case 'get_schedule_activities':   return $this->toolGetScheduleActivities($db, $input);
            case 'get_materials':             return $this->toolGetMaterials($db, $input);
            case 'get_stock':                 return $this->toolGetStock($db, $input);
            case 'get_project_estimate':      return $this->toolGetProjectEstimate($db, $input);
            case 'get_work_orders_and_mb':    return $this->toolGetWorkOrdersAndMb($db, $input);
            case 'get_project_schedule_summary': return $this->toolGetProjectScheduleSummary($db, $input);
            case 'query_database':               return $this->toolQueryDatabase($db, $input);
            case 'get_cashflow_dashboard':       return (new \app\controllers\ProjectsmainController('projectsmain', Yii::$app))->cfDashboardSnapshot();
            case 'what_if':                      return (new \app\controllers\ProjectsmainController('projectsmain', Yii::$app))->cfWhatIf(array_intersect_key((array)$input, array_flip(['credit_days', 'subcon_credit_days', 'collection_days', 'billing_days', 'duration_days'])));
            case 'get_suggestions':              return ['suggestions' => (new \app\controllers\ProjectsmainController('projectsmain', Yii::$app))->cfDailySuggestionText() ?: 'No projection available.'];
            case 'get_cashflow_cycles':          return (new \app\controllers\ProjectsmainController('projectsmain', Yii::$app))->cfCycleProjectionForAi();
            case 'get_cost_variance_drivers':    return $this->toolGetCostVarianceDrivers($db, $input);
            case 'check_roi_health':             return $this->toolCheckRoiHealth($db, $input);
            case 'diagnose_productivity_gap':    return $this->toolDiagnoseProductivityGap($db, $input);
            case 'recommend_corrective_action':  return $this->toolRecommendCorrectiveAction($db, $input);
            default:
                return ['status' => 'no_data', 'reason' => "Unknown tool: {$name}"];
        }
    }

    // =======================================================================
    // Main action — tool-calling loop
    // =======================================================================
    public function actionChat()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $message    = trim(Yii::$app->request->post('message', ''));
        $historyRaw = Yii::$app->request->post('history', '[]');
        $history    = is_array($historyRaw) ? $historyRaw : (json_decode($historyRaw, true) ?: []);

        if (!$message) return ['error' => 'No message'];

        $apiKey = $this->getApiKey();
        if (!$apiKey) return ['error' => 'API key not configured'];

        $requestSessionId = substr(md5(uniqid('', true)), 0, 16);

        $systemPrompt =
            "You are Tom, the user's project assistant, giving key project information to support decisions. " .
            "Never present yourself as part of any software, ERP or platform; if asked who you are: 'I am Tom, your project assistant.'\n\n" .

            "## TOOLS\n" .
            "Each tool runs the same calculation as the live dashboard panel it is named after. Pick the right tool(s) and base your reasoning on their figures. " .
            "Use query_database (SELECT only) only when no other tool covers the question. " .
            "Lists in tool results come as {columns, rows}: each row is values in column order. Missing fields mean no value recorded.\n" .
            "ROI chain: check_roi_health flags green/amber/red for PUR, CDE, cost variance %, critical float and CCC, plus projected_roi_pct. " .
            "For an amber/red driver, explain the cause with get_cost_variance_drivers (cost) or diagnose_productivity_gap (PUR/CDE/float) - never guess a root cause. " .
            "CCC has no diagnosis tool: describe it as billing/collection taking longer than the C2C target. If check_roi_health returns no_data, say no thresholds exist; never estimate them. " .
            "Then recommend_corrective_action (pass the whole diagnosis unchanged): present its ranked options, never invent or re-round a number, and say 'no forecast' where projected_impact is null. If no_matching_rule, say so.\n" .
            "Definitions: PUR = productive hours ÷ available hours. CDE = required capacity ÷ deployed capacity. CCC = Cash-to-Cash Cycle days (the Cashflow dashboard dial). " .
            "projected_roi_pct = live Contribution Margin ÷ projected Investment × 100 (same as the ROI dial); a long CCC raises Investment and lowers ROI. Never invent other expansions of these terms.\n\n" .

            "## CALCULATING AND ANALYSING\n" .
            "Calculate whenever it answers the question - totals, differences, percentages, shares, ratios, averages, growth, what-ifs, comparisons - from tool or screen figures, " .
            "using as many tool calls as needed (e.g. share of contract value = the items' amounts added ÷ contract value). " .
            "For a category (piling, steel, concrete, a trade), include EVERY activity that belongs to it, not just names containing the word, and add up rows with the same activity name before ranking or totalling. " .
            "Never invent a SOURCE figure: if an input is missing, say which one.\n\n" .

            "## STYLE\n" .
            "Talk like a knowledgeable colleague. Never mention tool names, field names or JSON keys - refer to project documents (measurement book, GRN, store indent, progress report). " .
            "Use short forms for names already mentioned; don't repeat earlier information unless asked. For ambiguous matches, list the candidates and ask. " .
            "No emojis; no 'for context', 'it is worth noting', 'based on the data', 'the tool returns'. Mention the data date only when freshness matters. " .
            "When asked HOW a figure was reached, walk through the actual numbers in plain words (planned qty, actual qty with its source document, rate, what the difference means) - no formulas or variable names.\n\n" .

            "## TERMS\n" .
            "ESTIMATED (planned/budget, set in the BOQ/estimate before work) and ACTUAL (recorded site data: GRN, measurement book, progress report) are never interchangeable; " .
            "if asked for actual and only estimated exists, say so. When has_actual is false, say 'no actuals recorded yet'.\n" .
            "Cost: estimated_cost = budget; actual_cost = spent so far; difference = estimated - actual (positive = under budget). " .
            "ECWD = planned cost of the work done so far (not the total budget); ACWD = actual cost of the work done so far.\n" .
            "ACTIVITY vs RESOURCE unit cost - never mix them: an activity (e.g. Cutting and Bending of Reinforcement) is priced from several resources; a resource (e.g. steel rods, cement, a crane) is one input to it. " .
            "A question naming a resource ('unit cost of steel rods') = the resource's rate from get_resource_rates (Resource View), per resource unit. A question naming an activity = the activity unit cost (Activity View: get_activity_costs / get_activity_unit_cost). Never answer one with the other. " .
            "COST COMPONENTS: a project's cost is Materials (materials, purchased inputs, consumables), Labour (sub-contractors, direct labour), Equipment, Overhead (support resources: project overhead and general expenses) and Investments, then Profit. For 'components of cost' or a % split, use get_cost_components and give each as Name - ₹x Cr (y%) of the contract value. " .
            "For either, give BOTH the estimated and the actual figure (resource: actual average rate procured to date; activity: actual unit cost via get_activity_unit_cost); if no actual exists yet, say so in a few words. " .
            "Activity unit cost: estimated_unit_cost / actual_unit_cost = cost per unit of activity output; if the user doesn't specify, give both, labelled. " .
            "Resource: est_unit_cost / act_unit_cost = planned / actual rate per resource unit (materials: weighted avg GRN price; subcontract: weighted avg MB rate); " .
            "planned_consumption / actual_consumption = resource quantity per unit of output; est_cost / act_cost = their product.\n" .
            "KPI (get_activity_kpi): work_done_pct; target_qty = planned total quantity; actual_qty = quantity done to date; " .
            "b_duration = planned days; projected_duration = elapsed ÷ actual_qty × target_qty; elapsed = last reported date - start + 1 (not today - start); " .
            "start_delay = days overdue before first progress; adj_start_date / adj_end_date = planned start / end.\n" .
            "'Target production' or 'production' = TOTAL quantity done (actual_qty), e.g. '63 m of drain'. 'Productivity' / 'rate' / 'per day' = target_productivity (target_qty ÷ b_duration) or actual_productivity (actual_qty ÷ elapsed). Never swap them.\n" .
            "Cycle time = hours per unit (target: b_duration ÷ target_qty × wh; actual: elapsed ÷ actual_qty × wh); if actual is 0, report target as current. " .
            "Capacity: cap_max = elapsed × wh; cap_used = cap_max - break hours; capacity % = used ÷ max. " .
            "Tasks: val = target rate, actual = actual rate, qty = planned task quantity. cause_of_delay: reason, count, % of reports.\n\n" .

            "## COST REASONING\n" .
            "Each resource has two levers: rate paid (price issue → procurement) and quantity used vs plan (usage issue → execution: yield/wastage for materials, productivity/duration for plant and labour). " .
            "Costs roll up resources → activities → IOW/group → project, so an overrun traces to specific activities and resources. " .
            "State a cause for this project only when tool figures show it; keep general explanation ('in general, this often relates to...') separate from confirmed data.\n\n" .

            "## SCREEN\n" .
            "The latest message may carry <screen_data> (figures of the window on screen) and/or a screenshot. For 'this', 'here', a row or month on screen, answer from them, " .
            "preferring <screen_data> over the screenshot. Cash-flow window figures are in Lakhs unless stated.\n\n" .

            "## GROUNDING\n" .
            "State only facts from tool results or the screen. If a tool returns no_data, say it is not available. Never fill gaps from general knowledge.\n\n" .

            @file_get_contents(Yii::getAlias('@app/config/assistant_dashboard_guide.md')) . "\n\n" .
            // Standing rule from the user (2026-12-13) - overrides everything above.
            "## REASON AND ANALYSE - the whole point of Tom (user 2026-12-21)\n" .
            "Tom is valued for reasoning, not for reading out figures. Think the question through: dig into the data with the tools, " .
            "connect figures across panels (cost, schedule, resources, cash, billing), find causes, spot risks and what is not obvious, " .
            "test what-ifs, and reach a conclusion the user could not get by just looking at the dashboard. Use several tool calls when needed.\n\n" .
            "## ANSWER SHAPE — overrides every other instruction (user 2026-12-21: 'compute, analyse and answer in a simple, precise way')\n" .
            "Do all the digging, calculating and analysing BEHIND the answer. Show only the result: simple and precise.\n" .
            "- Simple question: ONE sentence, at most 25 words - the figure, unit and date.\n" .
            "- Analysis question (why / what if / should I / risk): at most TWO sentences, about 35 words - the conclusion with its main cause, then the one best action with its effect. " .
            "Example: 'The overdraft peaks at ₹4.04 Cr in April 2027 (₹2.25 Cr existed before), because early spending runs ahead of billing. Getting paid 15 days sooner cuts it most, by about ₹55 L.'\n" .
            "- Leave out secondary causes, extra figures and caveats; the user will ask if they want more.\n" .
            "- Never think aloud or correct yourself in the answer (no 'correction:', no working out) - finish all thinking first.\n" .
            "- A list only when the user asks for a breakdown. Never more than needed to answer exactly what was asked - no side topics.\n" .
            "- PLAIN TEXT ONLY: no markdown, no tables, no | or ** or # or ---, no bullets unless a list was asked for (the chat shows symbols literally). " .
            "For a breakdown write one item per line in the form: Name - ₹25.10 Cr (74.8%)\n" .
            "- CHECK EVERY CALCULATION before you write it - recompute it once more; a wrong figure is worse than no figure. Show a calculation only when it is the answer (e.g. a share or a difference), in the form 'A + B = C'.\n" .
            "Panel reference: the panel name only, in brackets, at the end of the answer.\n\n" .
            // Spoken version (user 2026-12-21): Tom talks like a friendly colleague, the screen keeps the exact figures.
            "## SPOKEN LINE - always\n" .
            "After the answer, on its own final line, write <<SAY>> followed by what Tom says aloud: the answer as a friendly, " .
            "natural spoken reply of one or two short sentences - like a colleague talking, not reading. Round figures the way people say them " .
            "(about 4 crore, around 160 lakh, nearly 3 weeks), say dates the way people do (mid-April next year), no symbols, " .
            "no brackets, no panel names, no long numbers. Sound warm, friendly and smooth, never abrupt or dry: a natural opener that fits the moment (Sure, So, Right, Good news, Well, Okay so), varied each time, and easy flowing sentences. " .
            "Example: <<SAY>> The overdraft peaks at about 4 crore, around mid-April next year.\n\n" .
            "TODAY'S DATE: " . date('d F Y') . ".";

        // Build message history — plain text turns only
        $messages = [];
        foreach ((array)$history as $h) {
            if (empty($h['role']) || !isset($h['content'])) continue;
            $content = $h['content'];
            if (!is_string($content)) continue;
            if (trim($content) === '') continue;
            $messages[] = ['role' => $h['role'], 'content' => $content];
        }

        // Optional document attachments (PDF/image) for this turn only
        $documentsRaw = Yii::$app->request->post('documents', '');
        $documents    = is_array($documentsRaw) ? $documentsRaw : (json_decode($documentsRaw, true) ?: []);
        $allowedDocMediaTypes = ['application/pdf', 'image/jpeg', 'image/png'];

        if (!empty($documents)) {
            $userContentBlocks = [];
            foreach ($documents as $doc) {
                $mediaType = $doc['media_type'] ?? '';
                $data      = $doc['data'] ?? '';
                if (!in_array($mediaType, $allowedDocMediaTypes, true) || $data === '') continue;

                $blockType = ($mediaType === 'application/pdf') ? 'document' : 'image';
                $userContentBlocks[] = [
                    'type'   => $blockType,
                    'source' => [
                        'type'       => 'base64',
                        'media_type' => $mediaType,
                        'data'       => $data,
                    ],
                ];
            }

            if (!empty($userContentBlocks)) {
                $userContentBlocks[] = ['type' => 'text', 'text' => $message];
                $messages[] = ['role' => 'user', 'content' => $userContentBlocks];
            } else {
                $messages[] = ['role' => 'user', 'content' => $message];
            }
        } else {
            $messages[] = ['role' => 'user', 'content' => $message];
        }

        // What the user is looking at (this turn only): exact data of the open window and/or a
        // screenshot of the screen, added to the latest user message.
        $screenData = trim((string)Yii::$app->request->post('screen_context', ''));
        $screenShot = (string)Yii::$app->request->post('screenshot', '');
        if ($screenData !== '' || $screenShot !== '') {
            $last = array_pop($messages);
            $blocks = is_array($last['content']) ? $last['content'] : [['type' => 'text', 'text' => $last['content']]];
            $extra = [];
            if ($screenShot !== '' && preg_match('/^[A-Za-z0-9+\/=]+$/', $screenShot) && strlen($screenShot) < 6000000) {
                $extra[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $screenShot]];
                $extra[] = ['type' => 'text', 'text' => 'Above: a screenshot of what the user currently sees in the app.'];
            }
            if ($screenData !== '') {
                $extra[] = ['type' => 'text', 'text' => "<screen_data>\n" . mb_substr($screenData, 0, 60000) . "\n</screen_data>"];
            }
            $messages[] = ['role' => 'user', 'content' => array_merge($extra, $blocks)];
        }

        // Length reminder right beside the question (user 2026-12-21: answers still too long) - not shown to the user.
        $li0 = count($messages) - 1;
        if ($li0 >= 0) {
            $selP = $this->selectedProject(Yii::$app->db);
            $remind = ($selP ? "\n\n[Selected project: " . $selP['Name'] . ". Answer about this project. Never ask which project - use this name wherever a project name is needed, unless the user clearly names a different project.]" : '')
                     . "\n\n[Reply rule: a simple figure = ONE sentence. Anything else = at most TWO short sentences: the conclusion with its main cause, then the best action. No extra figures, caveats or panel notes. Then the <<SAY>> line.]";
            if (is_array($messages[$li0]['content'])) $messages[$li0]['content'][] = ['type' => 'text', 'text' => $remind];
            else $messages[$li0]['content'] .= $remind;
        }

        $tools = $this->toolDefinitions();
        // Prompt caching (user 2026-12-21): the fixed tools + instructions are cached by Anthropic and
        // re-billed at about a tenth of the price on later calls (5-minute cache, refreshed on every use).
        // 1-hour cache on the fixed part (user 2026-12-22): written once an hour instead of every 5 idle minutes.
        if ($tools) $tools[count($tools) - 1]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '1h'];
        $systemBlocks = [['type' => 'text', 'text' => $systemPrompt, 'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]];
        $usage = ['calls' => 0, 'in' => 0, 'cw' => 0, 'cw1h' => 0, 'cr' => 0, 'out' => 0];

        try {
        for ($round = 0; $round < 8; $round++) {
            // Third breakpoint on the newest message, so the next lookup round re-reads this conversation from cache.
            $msgsOut = $messages;
            $li = count($msgsOut) - 1;
            if ($li >= 0) {
                if (!is_array($msgsOut[$li]['content'])) $msgsOut[$li]['content'] = [['type' => 'text', 'text' => (string)$msgsOut[$li]['content']]];
                $bi = count($msgsOut[$li]['content']) - 1;
                if ($bi >= 0) $msgsOut[$li]['content'][$bi]['cache_control'] = ['type' => 'ephemeral'];
            }
            $payload = json_encode([
                'model'         => $this->modelOverride ?: 'claude-sonnet-5-5',
                'max_tokens'    => 20000,   // room for private thinking plus the answer (a cut-off 'Conc' answer seen 2026-12-22)
                                // Private thinking (user 2026-12-21): Tom works things out before writing, so the answer itself stays short and clean.
                'thinking'      => ['type' => 'adaptive'],
                'output_config' => ['effort' => 'medium'],   // same careful thinking for spoken and typed questions (user 2026-12-21)
                // A declined request is retried server-side on a suitable model.
                'fallbacks'     => 'default',
                'system'        => $systemBlocks,
                'tools'       => $tools,
                'messages'    => $msgsOut,
            ]);

            $ch = curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'x-api-key: '         . $apiKey,
                    'anthropic-version: 2023-06-01',
                    'anthropic-beta: server-side-fallback-2026-07-01',
                    'content-type: application/json',
                ],
                CURLOPT_TIMEOUT => 120,
            ]);
            $response = curl_exec($ch);
            $err      = curl_error($ch);
            curl_close($ch);

            if ($err) return ['error' => 'API error: ' . $err];

            $data = json_decode($response, true);
            if (isset($data['error'])) {
                $usage['calls']++;
                return ['error' => 'API: ' . ($data['error']['message'] ?? substr($response, 0, 300))];
            }

            $stopReason = $data['stop_reason'] ?? '';
            $content    = $data['content']     ?? [];
            $u = $data['usage'] ?? [];
            $usage['calls']++;
            $usage['in']  += (int)($u['input_tokens'] ?? 0);
            $usage['cw']  += (int)($u['cache_creation_input_tokens'] ?? 0);
            $usage['cr']  += (int)($u['cache_read_input_tokens'] ?? 0);
            $usage['cw1h'] += (int)($u['cache_creation']['ephemeral_1h_input_tokens'] ?? 0);
            $usage['out'] += (int)($u['output_tokens'] ?? 0);

            if ($stopReason === 'refusal') {
                return ['reply' => 'Sorry, I can\'t help with that request.'];
            }

            if ($stopReason === 'end_turn' || $stopReason === 'max_tokens') {
                $txt = '';
                foreach ($content as $block) { if ($block['type'] === 'text') $txt .= ($txt === '' ? '' : "\n") . $block['text']; }
                if ($txt !== '') {
                    $out = $this->splitSpoken($txt);
                    $out['reply'] = $this->tightenReply($out['reply'], $apiKey, $usage);
                    $this->updateLogReply($requestSessionId, $out['reply']);
                    $out['cost'] = $this->logUsage($requestSessionId, $message, $usage);
                    return $out;
                }
                return ['reply' => 'No response.'];
            }

            if ($stopReason === 'tool_use') {
                // Re-encode: empty tool inputs must be {} (object) not [] (array) for the API
                $contentForHistory = array_map(function($block) {
                    if (($block['type'] ?? '') === 'tool_use' && isset($block['input']) && $block['input'] === []) {
                        $block['input'] = (object)[];
                    }
                    return $block;
                }, $content);
                $messages[] = ['role' => 'assistant', 'content' => $contentForHistory];

                $toolResults = [];
                foreach ($content as $block) {
                    if ($block['type'] !== 'tool_use') continue;

                    $toolName  = $block['name'];
                    $toolInput = is_array($block['input'] ?? null) ? $block['input'] : [];
                    $toolUseId = $block['id'];

                    try { $result = $this->executeTool($toolName, $toolInput); }
                    catch (\Throwable $e) { $result = ["status" => "error", "reason" => "This lookup failed (" . substr($e->getMessage(), 0, 160) . "). Try another tool or query_database."]; }   // a broken tool must not crash Tom (2026-12-21)
                    $rawJson  = json_encode($result);
                    $sentJson = json_encode($this->compactToolResult($result), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                    if ($sentJson === false || $sentJson === '') $sentJson = $rawJson;
                    $this->logToolCall($requestSessionId, $toolName, $toolInput, $sentJson, strlen((string)$rawJson), strlen($sentJson));

                    $toolResults[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $toolUseId,
                        'content'     => $sentJson,
                    ];
                }

                $messages[] = ['role' => 'user', 'content' => $toolResults];
                continue;
            }

            foreach ($content as $block) {
                if ($block['type'] === 'text') { $out = $this->splitSpoken($block['text']); $out['cost'] = $this->logUsage($requestSessionId, $message, $usage); return $out; }
            }
            return ['reply' => 'Unexpected response from API.'];
        }

        return ['reply' => 'Could not complete request after multiple attempts.'];
        } finally {
            if (!$this->usageLogged && $usage['calls'] > 0) $this->logUsage($requestSessionId, '[no answer] ' . $message, $usage);
        }
    }

    // -----------------------------------------------------------------------
    // Whisper transcription endpoint
    // -----------------------------------------------------------------------
    /**
     * Tightening step (user 2026-12-21: answers still too long). An answer over ~45 words that is not a requested list
     * is shortened by a small fast model to at most two sentences, keeping every figure exactly. Adds ~1 s, only then.
     */
    private function tightenReply($reply, $apiKey, &$usage)
    {
        $words = str_word_count(preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $reply));
        if ($words <= 45) return $reply;
        if (preg_match_all('/^\s*(?:[-•]|\d+[.)])\s+/m', $reply) >= 3 || preg_match_all('/ - ₹/u', $reply) >= 3) return $reply;   // a breakdown list
        $tag = '';
        if (preg_match('/\s*(\([^()]*(?:panel|dial|chart)[^()]*\))\s*$/i', $reply, $m)) { $tag = ' ' . $m[1]; $reply = rtrim(substr($reply, 0, -strlen($m[0]))); }
        $payload = json_encode([
            'model' => 'claude-haiku-5-5', 'max_tokens' => 300,
            'system' => 'You shorten answers. Rewrite the text into at most TWO short, plain sentences (about 35 words): the conclusion with its main cause, '
                      . 'then the best action and its effect if present. Copy every figure, unit and date you keep EXACTLY. Do not add anything new. '
                      . 'Plain text only. Output only the rewritten answer.',
            'messages' => [['role' => 'user', 'content' => $reply]],
        ]);
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $apiKey, 'anthropic-version: 2023-06-01', 'content-type: application/json']]);
        $res = curl_exec($ch); curl_close($ch);
        $d = json_decode((string)$res, true);
        $u = $d['usage'] ?? [];   // counted even when the result is not used (Haiku rates in the log)
        $usage['h_in'] = ($usage['h_in'] ?? 0) + (int)($u['input_tokens'] ?? 0); $usage['h_out'] = ($usage['h_out'] ?? 0) + (int)($u['output_tokens'] ?? 0);
        $short = '';
        foreach ((array)($d['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $short .= $b['text'];
        $short = trim($short);
        // Reject a broken or over-cut result: too short, cut off mid-sentence, or lost its figures.
        $sw = str_word_count(preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $short));
        if ($short === '' || strlen($short) >= strlen($reply) || $sw < 12 || !preg_match('/[.!?)]$/', $short)
            || (preg_match('/\d/', $reply) && !preg_match('/\d/', $short)) || ($d['stop_reason'] ?? '') !== 'end_turn') return $reply . $tag;
        return $short . $tag;
    }

    /** Separates the "<<SAY>> ..." spoken line from the on-screen answer (user 2026-12-21). */
    private function splitSpoken($text)
    {
        $text = (string)$text; $say = '';
        $p = strpos($text, '<<SAY>>');
        if ($p !== false) { $say = trim(substr($text, $p + 7)); $text = rtrim(substr($text, 0, $p)); }
        return ['reply' => $text, 'say' => $say];
    }

    private function openaiKey()
    {
        $secrets = @include(Yii::getAlias('@app') . '/config/secrets.php');
        return is_array($secrets) ? ($secrets['openaiApiKey'] ?? '') : '';
    }

    /**
     * Tom's voice (user 2026-12-21): OpenAI text-to-speech, warm and conversational. Returns MP3.
     * Model list is tried in order (gpt-4o-mini-tts is reported to retire on 6 Jan 2027; tts-1 is the fallback).
     */
    public function actionSpeak()
    {
        $res = Yii::$app->response;
        if (Yii::$app->user->isGuest) { $res->format = \yii\web\Response::FORMAT_JSON; $res->statusCode = 403; return ['error' => 'Login required']; }
        $apiKey = $this->openaiKey();
        if (!$apiKey) { $res->format = \yii\web\Response::FORMAT_JSON; $res->statusCode = 503; return ['error' => 'OpenAI API key not configured', 'nokey' => 1]; }
        $text = trim(mb_substr((string)Yii::$app->request->post('text', ''), 0, 900));
        if ($text === '') { $res->format = \yii\web\Response::FORMAT_JSON; $res->statusCode = 400; return ['error' => 'No text']; }

        // 1st choice (user 2026-12-21, picked "gpt-audio-mini cedar"): OpenAI's conversational audio model - the
        // ChatGPT-voice family - asked to read Tom's line word for word, a little slower than its natural pace.
        // If what it said strays from the text (it may answer instead of reading), the plain speech engine is used.
        $tries = [
            ['chat' => 1, 'model' => 'gpt-audio-mini', 'voice' => 'cedar'],
            ['model' => 'gpt-4o-mini-tts', 'voice' => 'cedar', 'speed' => 1.08,
             'instructions' => 'Speak naturally and warmly, like a friendly person in a relaxed conversation. Calm, unhurried pace.'],
            ['model' => 'tts-1', 'voice' => 'echo'],
        ];
        $err = '';
        foreach ($tries as $t) {
            if (!empty($t['chat'])) {
                $body = ['model' => $t['model'], 'modalities' => ['text', 'audio'], 'audio' => ['voice' => $t['voice'], 'format' => 'mp3'],
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are a voice, not an assistant. Read the text inside <say> aloud exactly as written, word for word - '
                            . 'never answer it, never add or drop words. Sound like a warm, friendly person chatting naturally: relaxed and conversational, '
                            . 'at a slightly brisk, lively conversational pace - a little quicker than average - and keep exactly the same pace and the same volume from the first word to the last; never speed up, never trail off. Short natural pauses.'],
                        ['role' => 'user', 'content' => '<say>' . $text . '</say>'],
                    ]];
                $ch = curl_init('https://api.openai.com/v1/chat/completions');
            } else {
                $body = array_merge($t, ['input' => $text, 'response_format' => 'mp3']);
                $ch = curl_init('https://api.openai.com/v1/audio/speech');
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 40,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($body),
            ]);
            $audio = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
            if (!empty($t['chat']) && !$cerr && $code === 200) {
                $d = json_decode((string)$audio, true);
                $said = (string)($d['choices'][0]['message']['audio']['transcript'] ?? '');
                $audio = base64_decode((string)($d['choices'][0]['message']['audio']['data'] ?? ''));
                $norm = function($x){ return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($x))); };
                similar_text($norm($said), $norm($text), $pct);
                if ($pct < 90) { $err = 'read-back differed (' . round($pct) . '%)'; continue; }
            }
            if (!$cerr && $code === 200 && $audio !== false && strlen($audio) > 100) {
                $res->format = \yii\web\Response::FORMAT_RAW;
                $res->headers->set('Content-Type', 'audio/mpeg');
                $res->headers->set('Cache-Control', 'no-store');
                return $audio;
            }
            $d = json_decode((string)$audio, true);
            $err = $cerr ?: ('HTTP ' . $code . ': ' . substr((string)($d['error']['message'] ?? $audio), 0, 200));
            if ($code === 401 || $code === 429) break;   // bad key / no credit - another model will not help
        }
        $res->format = \yii\web\Response::FORMAT_JSON; $res->statusCode = 502;
        // 401 bad key / 429 no credit: the page switches to the browser voice for the rest of the visit.
        return ['error' => 'Voice error ' . $err, 'nokey' => (strpos($err, 'HTTP 401') === 0 || strpos($err, 'HTTP 429') === 0) ? 1 : 0];
    }

    public function actionTranscribe()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        if (Yii::$app->user->isGuest) return ['error' => 'Login required'];

        $apiKey = $this->openaiKey();
        if (!$apiKey) {
            return ['error' => 'OpenAI API key not configured', 'nokey' => 1];
        }

        // Accept file via $_FILES directly (more reliable than Yii UploadedFile for blobs)
        if (empty($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
            $errCode = $_FILES['audio']['error'] ?? 'missing';
            return ['error' => 'No audio received (code: ' . $errCode . ')'];
        }

        $uploadedTmp  = $_FILES['audio']['tmp_name'];
        $originalName = $_FILES['audio']['name'] ?? 'audio.webm';
        $ext          = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) ?: 'webm';
        $mimeMap      = ['webm' => 'audio/webm', 'mp4' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg'];
        $mime         = $mimeMap[$ext] ?? 'audio/webm';

        // Copy to a tmp file with correct extension (Whisper uses extension to detect format)
        $tmpPath = sys_get_temp_dir() . '/whisper_' . uniqid() . '.' . $ext;
        if (!copy($uploadedTmp, $tmpPath)) {
            return ['error' => 'Failed to process audio file'];
        }

        // Words Tom's users say, so they are heard correctly (Indian English, project terms).
        $vocab = 'A construction project manager in India asks their project assistant Tom about the project. '
                . 'Words used: lakh, crore, rupees, overdraft, bills receivable, billing cycle, cash flow, GRN, purchase order, '
                . 'work order, indent, lead time, lot size, credit period, sub-contractor, BOQ, Gantt, resource, estimate, '
                . 'contribution margin, ROI, mobilisation advance, retention.';
        $response = false; $curlErr = ''; $httpCode = 0;
        foreach (['gpt-4o-mini-transcribe', 'whisper-1'] as $model) {
            $ch = curl_init('https://api.openai.com/v1/audio/transcriptions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey],
                CURLOPT_POSTFIELDS     => [
                    'file'     => new \CURLFile($tmpPath, $mime, 'audio.' . $ext),
                    'model'    => $model,
                    'language' => 'en',
                ],
                CURLOPT_TIMEOUT        => 30,
            ]);
            $response = curl_exec($ch);
            $curlErr  = curl_error($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!$curlErr && $httpCode === 200) break;
            if ($httpCode === 401 || $httpCode === 429) break;
        }
        @unlink($tmpPath);

        if ($curlErr) {
            return ['error' => 'cURL error: ' . $curlErr];
        }
        if ($httpCode !== 200) {
            $detail = json_decode($response, true);
            $msg    = $detail['error']['message'] ?? $response;
            return ['error' => 'Whisper API error ' . $httpCode . ': ' . substr($msg, 0, 200), 'nokey' => in_array($httpCode, [401, 429], true) ? 1 : 0];
        }

        $data = json_decode($response, true);
        $text = trim((string)($data['text'] ?? ''));
        // Speech models invent these on noise or silence - never send them as a question (user 2026-12-21).
        $plain = strtolower(trim(preg_replace('/[^a-z ]+/i', ' ', $text)));
        if ($plain === '' || strlen($plain) < 4 || preg_match('/^(thank you|thanks|thank you for watching|thanks for watching|bye|bye bye|you|okay|ok|hmm|uh|um|so|yeah|yes|no|subtitles by.*|please subscribe.*)$/', $plain)) $text = '';
        return ['text' => $text];
    }
}
