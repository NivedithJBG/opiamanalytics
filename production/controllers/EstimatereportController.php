<?php
namespace app\controllers;

use Yii;
use yii\web\Controller;

class EstimatereportController extends Controller
{
    public function beforeAction($action)
    {
        $this->enableCsrfValidation = false;
        return parent::beforeAction($action);
    }

    /* IOW-grouped estimate (BOQ-style) for a project: each activity's Unit,
       Quantity, Rate and Amount, grouped under its IOW Group
       (iow_groups.name, e.g. "Civil Works") — the only grouping tier now
       that there is no separate per-project IOW-item name.

       Every IOW Group and activity created for this project shows here
       immediately — a group with no activities yet still gets its own
       (empty) section, and an activity with no schedule bar / no rate yet
       still shows as a row with Quantity/Rate/Amount at 0, rather than
       being silently excluded until pricing is entered. All joins below
       are LEFT JOINs for exactly this reason. */
    public function actionGet()
    {
        $projectId = (int)$_POST['projectid'];
        if (!$projectId) return json_encode(['error' => 'Yes', 'errortext' => 'No project.']);

        $db = Yii::$app->db;

        $project = $db->createCommand(
            "SELECT Name FROM projects WHERE Project_Id = :pid",
            [':pid' => $projectId]
        )->queryOne();

        // Sub Groups (same structure as the Gantt): each activity's Sub Group.
        $costCtrl = new \app\controllers\ProjectsmainController('projectsmain', Yii::$app);
        $costCtrl->_sgEnsure();
        // New expense heads posted to the project get a resource allocated (user 2026-12-08).
        \app\controllers\ProjectsmainController::cfSyncExpenseResources($projectId);
        $subRows = $db->createCommand(
            "SELECT id, iow_group_id, name FROM wbs_subgroups WHERE project_id = :pid AND status = 0 ORDER BY sortorder ASC, id ASC",
            [':pid' => $projectId]
        )->queryAll();

        $rows = $db->createCommand("
            SELECT
                go.iow_group_id                              AS iow_id,
                COALESCE(MAX(sgm.subgroup_id), 0)            AS subgroup_id,
                ig.name                                      AS iow_name,
                go.sortorder                                 AS iow_sortorder,
                wa.id                                        AS activity_row_id,
                wa.activity_Id                                AS lib_activity_id,
                sa.id                                          AS sched_id,
                wa.activity_Name                              AS activity_name,
                wa.activity_Unit                               AS unit,
                wa.sortorder                                  AS act_sortorder,
                -- Quantity = the Gantt quantity (scheduleactivities) when the activity is on
                -- the Gantt; the estimate's own copy only for estimate-only rows (overheads).
                COALESCE(MAX(sa.quantity), MAX(pe.activity_qty), 0) AS quantity,
                -- Rate = the project's own resource allocation (Resource Allocation
                -- popup: sum of rate x quantity). No resources allocated in the
                -- project = 0 until they are added there (never the library rate).
                COALESCE(
                    (SELECT ROUND(SUM(pern.rate * pern.quantity), 2) FROM pricing_estimate_resources_new pern
                     WHERE pern.activity_id = wa.id AND pern.project_id = go.project_id AND pern.pricing_status = 0),
                    0
                )                                              AS rate
            FROM iow_group_order go
            LEFT JOIN iow_groups ig ON ig.id = go.iow_group_id AND ig.status = 0
            LEFT JOIN workgroup_activities_new wa ON wa.iow_group_id = go.iow_group_id AND wa.project_Id = go.project_id AND wa.pr_status = 0
            LEFT JOIN scheduleactivities sa ON sa.activity_id = wa.id AND sa.projectId = go.project_id AND sa.status = 0
            LEFT JOIN wbs_subgroup_activities sgm ON sgm.wan_id = wa.id
            LEFT JOIN pricing_estimate_new pe
                   ON pe.activity_Id = wa.id AND pe.project_Id = go.project_id AND pe.pricing_status = 0
            WHERE go.project_id = :pid
            GROUP BY go.iow_group_id, wa.id
            ORDER BY (ig.name = 'Support Activities') ASC, COALESCE(go.sortorder, 999999) ASC, go.iow_group_id ASC, wa.sortorder ASC, wa.id ASC
        ", [':pid' => $projectId])->queryAll();

        // Cost-of-work-done figures reuse the exact same formula as the Cost
        // Dashboard's "Cost of Activity" panel (ProjectsmainController::
        // actionCostdashboardactivity + newganttview.php's _renderCostOfActivity)
        // rather than recomputing a different approximation here.
        $origPost = $_POST;

        // Resource View: every resource allocated to the project's activities, summed
        // over the whole project (same figures as the Activity View, split by resource).
        $resByAct = [];
        foreach ($db->createCommand(
            "SELECT pern.activity_id, pern.resource_Id AS rid, pern.rate, pern.quantity,
                    COALESCE(NULLIF(r.Name, ''), pern.display_name, '') AS name, COALESCE(r.Unit, '') AS unit,
                    pern.resourcetype_Id AS tid, COALESCE(rt.Name, 'Other') AS tname, COALESCE(rt.sortorder, 999) AS tsort
             FROM pricing_estimate_resources_new pern
             LEFT JOIN resources r ON r.Resource_Id = pern.resource_Id
             LEFT JOIN resourcetype rt ON rt.ResourceType_Id = pern.resourcetype_Id
             WHERE pern.project_id = :pid AND pern.pricing_status = 0", [':pid' => $projectId])->queryAll() as $pr) {
            $resByAct[(int)$pr['activity_id']][] = $pr;
        }
        $rv = [];   // resource key => totals
        $rvKey = function ($rid, $name) { return $rid ? 'r' . (int)$rid : 'n' . strtolower(trim((string)$name)); };

        /* Group into IOW Group sections with subtotal, plus a grand total.
           Each section is keyed by iow_group_id, now the sole grouping
           tier (no per-project IOW-item name to split/merge across). */
        $groups   = [];
        $byIow    = [];
        $grandTotal = 0.0;
        $grandTotalActual = 0.0;
        $grandRevenue = 0.0;
        // Quoted rate per activity (Project Cost popup's Qtd Rate, cf_dashboard_targets).
        $qtd = $db->createCommand(
            "SELECT metric_key, target_value FROM cf_dashboard_targets WHERE project_id = :p AND metric_key LIKE 'qtd\\_rate\\_%'", [':p' => $projectId]
        )->queryAll(\PDO::FETCH_KEY_PAIR);
        foreach ($rows as $r) {
            $iowKey = (int)$r['iow_id'];
            if (!isset($byIow[$iowKey])) {
                $byIow[$iowKey] = [
                    'iow_id'           => (int)$r['iow_id'],
                    'iow_name'         => $r['iow_name'],
                    'items'            => [],
                    'subtotal'         => 0.0,
                    'subtotal_actual'  => 0.0,
                    'subtotal_revenue' => 0.0,
                ];
                $groups[] = $iowKey;
            }

            // Empty IOW (no activity attached yet) — the LEFT JOIN chain
            // still produces one row per IOW with wa.id NULL so the
            // section above gets created; nothing else to add here.
            if ($r['activity_row_id'] === null) continue;

            $qty    = (float)$r['quantity'];
            // Project Overhead in Days (user 2027-01-02): estimated quantity = the Gantt's B. Duration,
            // actual = its A. Duration; the project card only when there is no schedule.
            $ohActDays = null;
            if (!$r['sched_id'] && in_array(strtolower(trim((string)$r['unit'])), ['day', 'days', 'dys', 'dy'], true)) {
                if (!isset($gSpan)) $gSpan = \app\controllers\ProjectsmainController::cfGanttSpan($projectId);
                $schedDays = $gSpan ? $gSpan['a_days'] : null;   // actual: the Gantt's A. Duration
                if (!isset($cardDays)) $cardDays = (int)$db->createCommand("SELECT duration FROM projects WHERE Project_Id = :p", [':p' => $projectId])->queryScalar();
                $ohActDays = $schedDays ?: ($cardDays > 0 ? $cardDays : null);
                $planDays = $gSpan ? $gSpan['b_days'] : ($cardDays > 0 ? $cardDays : null);   // estimate: the Gantt's B. Duration
                if ($planDays > 0 && abs($planDays - $qty) > 0.001) {
                    $qty = (float)$planDays;
                    // keep the stored quantity in step, so every other screen uses the same days
                    $db->createCommand("UPDATE pricing_estimate_new SET activity_qty = :q WHERE activity_Id = :w AND project_Id = :p AND pricing_status = 0",
                        [':q' => $qty, ':w' => (int)$r['activity_row_id'], ':p' => $projectId])->execute();
                }
            }
            $rate   = (float)$r['rate'];
            $amount = $qty * $rate;
            foreach ($resByAct[(int)$r['activity_row_id']] ?? [] as $pr) {
                $k = $rvKey($pr['rid'], $pr['name']);
                if (!isset($rv[$k])) $rv[$k] = ['resource_id' => (int)$pr['rid'], 'name' => $pr['name'], 'unit' => $pr['unit'], 'type' => $pr['tname'], 'tsort' => (int)$pr['tsort'],
                                                 'quantity' => 0.0, 'amount' => 0.0, 'work_done_qty' => 0.0, 'a_amount' => 0.0];
                $rv[$k]['quantity'] += (float)$pr['quantity'] * $qty;
                $rv[$k]['amount']   += (float)$pr['rate'] * (float)$pr['quantity'] * $qty;
            }

            // Cost of work done — same formula as the Cost Dashboard's
            // "Cost of Activity" panel: Σ(unit-rate × consumption) × qty done.
            // Scheduled activities (sched_id) use actid; estimate-only
            // activities like Project Overhead (see ProjectsController::
            // _seedProjectOverheadActivity — no Gantt bar, so no work-done
            // qty either) use wan_id instead — same actionCostdashboardactivity
            // call, matching the fallback path the Manage Cost popup already
            // uses for these ("Cost Per Day" dial).
            $workDoneQty = 0.0; $eAmount = 0.0; $aAmount = 0.0; $actualRate = $rate; $ucRan = false;
            $resources = [];
            // Estimate-only activities (Project Overhead etc. — no
            // scheduleactivities row) are identified specifically by
            // lib_activity_id being one of the two auto-seeded ones, NOT
            // by "no sched_id", to avoid running this per-row DB call for
            // every ordinary activity that simply hasn't been scheduled
            // yet — that would multiply this table's query count by its
            // full activity count for no benefit.
            $isOverheadRow = !$r['sched_id'] && in_array((int)$r['lib_activity_id'], [87, 89], true);
            if ($r['sched_id'] || $isOverheadRow) {
                $_POST = $r['sched_id'] ? ['actid' => (int)$r['sched_id']] : ['wan_id' => (int)$r['activity_row_id']];
                $cd = json_decode($costCtrl->actionCostdashboardactivity(), true) ?: [];
                $workDoneQty = (float)($cd['last_report_qty'] ?? 0);
                $estUCTotal = 0.0; $actUCTotal = 0.0; $hasActual = false; $ucRan = true;
                foreach (($cd['items'] ?? []) as $it) {
                    $estUC  = (float)($it['rate'] ?? 0);
                    $plannedCons = (float)($it['planned_consumption'] ?? 0);
                    $estUCTotal += $estUC * $plannedCons;
                    $hasAct = isset($it['actual_unit_cost']) && $it['actual_unit_cost'] !== null;
                    $actUC  = $hasAct ? (float)$it['actual_unit_cost'] : $estUC;
                    $actUCTotal += $actUC * (float)($it['actual_consumption'] ?? 0);
                    if ($hasAct) $hasActual = true;

                    // Per-resource breakdown for the activity's hover tooltip —
                    // quantity consumed per unit of this activity, at estimated rate,
                    // plus its actual cost (same fields the Cost Dashboard's "Cost of
                    // Resources" panel bar-tooltip uses) so the A.Amount/Rate columns
                    // can show the identical Est-vs-Act resource bar chart on hover.
                    $actualCons = (float)($it['actual_consumption'] ?? 0);
                    $resources[] = [
                        'name'        => $it['name'] ?? '',
                        'unit'        => $it['unit'] ?? '',
                        'qty'         => $plannedCons,
                        'rate'        => $estUC,
                        'amount'      => $estUC * $plannedCons,
                        'act_rate'    => $actUC,
                        'act_qty'     => $actualCons,
                        'act_amount'  => $actUC * $actualCons,
                        'has_actual'  => $hasAct,
                    ];
                }
                $mult = $r['sched_id'] ? $workDoneQty : ($ohActDays ?: $qty);
                foreach (($cd['items'] ?? []) as $it) {
                    $k = $rvKey($it['resource_id'] ?? 0, $it['name'] ?? '');
                    if (!isset($rv[$k])) $rv[$k] = ['resource_id' => (int)($it['resource_id'] ?? 0), 'name' => $it['name'] ?? '', 'unit' => $it['unit'] ?? '', 'type' => ($it['type_name'] ?? '') ?: 'Other', 'tsort' => 999,
                                                     'quantity' => 0.0, 'amount' => 0.0, 'work_done_qty' => 0.0, 'a_amount' => 0.0];
                    $estUC = (float)($it['rate'] ?? 0);
                    $hasAct = isset($it['actual_unit_cost']) && $it['actual_unit_cost'] !== null;
                    if ($hasActual) { $cons = (float)($it['actual_consumption'] ?? 0); $uc = $hasAct ? (float)$it['actual_unit_cost'] : $estUC; }
                    else            { $cons = (float)($it['planned_consumption'] ?? 0); $uc = $estUC; }
                    $rv[$k]['work_done_qty'] += $cons * $mult;
                    $rv[$k]['a_amount']      += $uc * $cons * $mult;
                }
                if ($r['sched_id']) {
                    // Scheduled activity: Amount scales with work actually
                    // done, so Actual Rate = Actual Amount ÷ Qty Done.
                    $eAmount = $estUCTotal * $workDoneQty;
                    $aAmount = $hasActual ? ($actUCTotal * $workDoneQty) : $eAmount;
                    $actualRate = $workDoneQty > 0 ? ($aAmount / $workDoneQty) : $rate;
                } else {
                    // Estimate-only activity (Project Overhead etc.): there is
                    // no Gantt work-done qty to divide by — the resource-rate
                    // sum itself IS the per-unit (e.g. per-Day) rate, exactly
                    // like the "Cost Per Day" dial's Est/Act figures.
                    $eAmount = $estUCTotal * $qty;
                    $aDays   = $ohActDays ?: $qty;   // overhead actual: schedule days
                    $aAmount = ($hasActual ? $actUCTotal : $estUCTotal) * $aDays;
                    $actualRate = $hasActual ? $actUCTotal : $rate;
                }
            }

            $qRate   = (float)($qtd['qtd_rate_' . (int)$r['activity_row_id']] ?? 0);
            $revenue = $qty * $qRate;
            $byIow[$iowKey]['items'][] = [
                'subgroup_id'     => (int)$r['subgroup_id'],
                'sched_id'        => (int)$r['sched_id'],
                'wan_id'          => (int)$r['activity_row_id'],
                'lib_activity_id' => (int)$r['lib_activity_id'],
                'activity_name'   => $r['activity_name'],
                'unit'            => $r['unit'],
                'quantity'        => $qty,
                'rate'            => $rate,
                'amount'          => $amount,
                'work_done_qty'   => $workDoneQty,
                'e_amount'        => $eAmount,
                'a_amount'        => $aAmount,
                'actual_rate'     => $actualRate,
                'est_uc'          => $ucRan ? $estUCTotal : $rate,   // estimated unit cost (resources), for the over-estimate check
                'has_actual'      => $ucRan && $hasActual,
                'qtd_rate'        => $qRate,
                'revenue'         => $revenue,
                'margin'          => $revenue - $amount,
                'resources'       => $resources,
            ];
            $byIow[$iowKey]['subtotal_revenue'] += $revenue;
            $grandRevenue += $revenue;
            $byIow[$iowKey]['subtotal'] += $amount;
            $byIow[$iowKey]['subtotal_actual'] += $aAmount;
            $grandTotal += $amount;
            $grandTotalActual += $aAmount;
        }
        $_POST = $origPost;

        // Each section: activities directly under the IOW Group first, then each
        // Sub Group (in order) with its activities and its own subtotal.
        $sections = [];
        foreach ($groups as $iowKey) {
            $sec = $byIow[$iowKey];
            $subs = [];
            foreach ($subRows as $sr) {
                if ((int)$sr['iow_group_id'] === $iowKey) $subs[(int)$sr['id']] = ['id' => (int)$sr['id'], 'name' => $sr['name'], 'subtotal' => 0.0, 'subtotal_actual' => 0.0, 'subtotal_revenue' => 0.0];
            }
            $direct = []; $bySub = [];
            foreach ($sec['items'] as $it) {
                $sid = $it['subgroup_id'];
                if ($sid && isset($subs[$sid])) {
                    $bySub[$sid][] = $it;
                    $subs[$sid]['subtotal'] += $it['amount'];
                    $subs[$sid]['subtotal_actual'] += $it['a_amount'];
                    $subs[$sid]['subtotal_revenue'] += $it['revenue'];
                } else {
                    $it['subgroup_id'] = 0;
                    $direct[] = $it;
                }
            }
            $items = $direct;
            foreach ($subs as $sid => $sg) { foreach ($bySub[$sid] ?? [] as $it) $items[] = $it; }
            $sec['items'] = $items;
            $sec['subgroups'] = array_values($subs);
            $sections[] = $sec;
        }

        return json_encode([
            'error'              => 'No',
            'project_name'       => $project ? $project['Name'] : '',
            'sections'           => $sections,
            'grand_total'        => $grandTotal,
            'grand_total_actual' => $grandTotalActual,
            'grand_revenue'      => $grandRevenue,
            'resource_view'      => $this->_resourceView($rv),
        ]);
    }

    // Resource View sections: one per resource type (in the type order), resources by name.
    private function _resourceView($rv)
    {
        $byType = [];
        foreach ($rv as $x) {
            if (abs($x['amount']) < 0.005 && abs($x['a_amount']) < 0.005 && abs($x['quantity']) < 0.0005) continue;
            $t = $x['type'];
            if (!isset($byType[$t])) $byType[$t] = ['type' => $t, 'tsort' => $x['tsort'], 'items' => [], 'subtotal' => 0.0, 'subtotal_actual' => 0.0];
            $byType[$t]['tsort'] = min($byType[$t]['tsort'], $x['tsort']);
            $x['rate']        = $x['quantity'] > 0 ? $x['amount'] / $x['quantity'] : 0.0;
            $x['actual_rate'] = $x['work_done_qty'] > 0 ? $x['a_amount'] / $x['work_done_qty'] : $x['rate'];
            unset($x['tsort']);
            $byType[$t]['items'][] = $x;
            $byType[$t]['subtotal'] += $x['amount'];
            $byType[$t]['subtotal_actual'] += $x['a_amount'];
        }
        usort($byType, function ($a, $b) { return $a['tsort'] <=> $b['tsort'] ?: strcmp($a['type'], $b['type']); });
        foreach ($byType as &$t) { usort($t['items'], function ($a, $b) { return strcasecmp($a['name'], $b['name']); }); unset($t['tsort']); }
        return array_values($byType);
    }

    /* Edits Unit/Quantity from the Project Estimate popup's IOW row-list
       (the "Edit" pencil there). Writes to every place that value is
       read from: pricing_estimate_new.activity_qty (what actionGet()
       above actually selects as "quantity"), workgroup_activities_new
       (the project-instance record, cycle_Unit/cycle_Quantity — same
       columns actionWbsactivityupdate's sibling logic keeps in sync),
       and scheduleactivities (the live Gantt bar, if this activity has
       one yet) so the Gantt and this report never disagree. */
    public function actionUpdateunitqty()
    {
        $wanId  = (int)($_POST['wan_id'] ?? 0);
        $schedId = (int)($_POST['sched_id'] ?? 0);
        $unit   = trim($_POST['unit'] ?? '');
        $qty    = (float)($_POST['quantity'] ?? 0);
        if (!$wanId) return json_encode(['error' => 'Yes', 'errortext' => 'No activity id.']);

        $db = Yii::$app->db;

        $wan = $db->createCommand(
            "SELECT id, project_Id FROM workgroup_activities_new WHERE id=:id LIMIT 1",
            [':id' => $wanId]
        )->queryOne();
        if (!$wan) return json_encode(['error' => 'Yes', 'errortext' => 'Activity not found.']);
        $projectId = (int)$wan['project_Id'];

        $db->createCommand(
            "UPDATE workgroup_activities_new SET activity_Unit=:u, cycle_Unit=:u, cycle_Quantity=:q WHERE id=:id",
            [':u' => $unit, ':q' => $qty, ':id' => $wanId]
        )->execute();

        $peExists = $db->createCommand(
            "SELECT pricing_estimate_Id FROM pricing_estimate_new WHERE project_Id=:p AND activity_Id=:a LIMIT 1",
            [':p' => $projectId, ':a' => $wanId]
        )->queryScalar();
        if ($peExists) {
            $db->createCommand(
                "UPDATE pricing_estimate_new SET activity_qty=:q WHERE pricing_estimate_Id=:id",
                [':q' => $qty, ':id' => $peExists]
            )->execute();
        } else {
            $db->createCommand()->insert('pricing_estimate_new', [
                'project_Id'         => $projectId,
                'activity_Id'        => $wanId,
                'activity_qty'       => $qty,
                'specific_rate'      => 0,
                'est_activity_Id'    => 0,
                'pricing_status'     => 0,
                'operations_status'  => 0,
                'primavera_id'       => 0,
            ])->execute();
        }

        // The Estimate shows the Gantt quantity, so a quantity entered here always
        // goes to the activity's Gantt bar too (found by activity when not sent).
        if (!$schedId) {
            $schedId = (int)$db->createCommand(
                "SELECT id FROM scheduleactivities WHERE activity_id=:w AND projectId=:p AND status=0 LIMIT 1",
                [':w' => $wanId, ':p' => $projectId]
            )->queryScalar();
        }
        if ($schedId) {
            $db->createCommand(
                "UPDATE scheduleactivities SET unit=:u, quantity=:q WHERE id=:id AND projectId=:p AND status=0",
                [':u' => $unit, ':q' => $qty, ':id' => $schedId, ':p' => $projectId]
            )->execute();
            \app\controllers\ProjectsmainController::saQtyDuration((int)$schedId, (int)$projectId);
        }

        return json_encode(['error' => 'No']);
    }
}
