<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Core\Database;
use MedEx\Rules\MedexRules;

/**
 * Module 8 (Customer Service): a report about a pharmacy goes to that pharmacy first.
 * If the pharmacy has not responded within 24 hours, the report is moved to Customer
 * Service automatically and CS, the pharmacy and the customer are notified.
 *
 * Runs at most every 15 minutes, triggered by normal traffic (runIfDue) or by cron
 * (php backend/bin/escalate-reports.php).
 */
final class ReportEscalationService
{
    private const JOB = 'report_auto_escalation';
    private const INTERVAL_SECONDS = 15 * 60;
    private const ACTOR_NAME = 'MedEx System (auto-escalation)';

    public function __construct(private readonly Database $db, private readonly RealtimeBus $realtime)
    {
    }

    public function runIfDue(): int
    {
        try {
            // Claim the job atomically so two requests do not run it at the same time.
            $claimed = $this->db->execute(
                'INSERT INTO system_jobs (job_name, last_run_at) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE last_run_at = IF(last_run_at < ?, VALUES(last_run_at), last_run_at)',
                [self::JOB, Database::now(), gmdate('Y-m-d H:i:s', time() - self::INTERVAL_SECONDS)]
            );
            return $claimed > 0 ? $this->run() : 0;
        } catch (\Throwable $e) {
            error_log('[MedEx] Report auto-escalation failed: ' . $e->getMessage());
            return 0;
        }
    }

    public function run(): int
    {
        $hours = MedexRules::STORE_RESPONSE_DEADLINE_HOURS;
        $overdue = $this->db->select(
            "SELECT pr.report_id, pr.reference_code, pr.user_id, pr.merchant_id, mp.shop_name
             FROM problem_reports pr
             LEFT JOIN merchant_profiles mp ON mp.merchant_id = pr.merchant_id
             WHERE pr.merchant_id IS NOT NULL AND pr.status = 'open'
               AND pr.store_responded_at IS NULL AND pr.created_at < ?",
            [gmdate('Y-m-d H:i:s', time() - $hours * 3600)]
        );
        if ($overdue === []) {
            return 0;
        }
        $systemActorId = $this->db->scalar("SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id ASC LIMIT 1");
        if ($systemActorId === null) {
            return 0;
        }
        $reason = "Pharmacy did not respond within {$hours} hours.";
        $count = 0;
        foreach ($overdue as $report) {
            $count += $this->db->transaction(function (Database $db) use ($report, $reason, $systemActorId, $hours): int {
                $now = Database::now();
                // Re-check inside the transaction so a store reply that just arrived wins.
                $changed = $db->execute(
                    "UPDATE problem_reports SET status = 'escalated', escalated_at = ?, escalated_reason = ?, updated_at = ?
                     WHERE report_id = ? AND status = 'open' AND store_responded_at IS NULL",
                    [$now, "Auto-escalated: {$reason}", $now, (int) $report['report_id']]
                );
                if ($changed !== 1) {
                    return 0;
                }
                $db->execute(
                    "INSERT INTO problem_report_status_history (report_id, status, changed_by_id, changed_by_name, changed_by_role, note, created_at)
                     VALUES (?, 'escalated', ?, ?, 'admin', ?, ?)",
                    [(int) $report['report_id'], (int) $systemActorId, self::ACTOR_NAME, "Moved to Customer Service automatically. {$reason}", $now]
                );
                $notifier = new Notifier($db);
                $store = $report['shop_name'] ?: 'The pharmacy';
                $ref = $report['reference_code'];
                $notifier->toRoles(['customer_service', 'admin'], "Auto-escalated ticket {$ref}", "{$store} did not respond within {$hours} hours. Please take over {$ref}.", 'Feedback');
                $notifier->toUser((int) $report['merchant_id'], "Ticket {$ref} moved to Customer Service", "No response was received within {$hours} hours, so Customer Service is now handling this ticket.", 'Feedback');
                $notifier->toUser((int) $report['user_id'], "Your report {$ref} was escalated", "Customer Service is now handling your report because the pharmacy did not respond within {$hours} hours.", 'Feedback');
                return 1;
            });
        }
        if ($count > 0) {
            $this->realtime->sync('full');
        }
        return $count;
    }
}
