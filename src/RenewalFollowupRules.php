<?php

declare(strict_types=1);

namespace CustomerSuite;

use DateTimeImmutable;
use DateTimeZone;

final class RenewalFollowupRules
{
    public function __construct(private readonly Database $db)
    {
    }

    public function lock(int $company): void
    {
        $this->db->run('INSERT INTO renewal_followup_locks (company_id) VALUES (?) ON DUPLICATE KEY UPDATE company_id=company_id', [$company]);
    }

    public function list(Access $actor, int $company): array
    {
        $actor->allow($company, 'manager');
        return $this->db->rows('SELECT r.*,v.settings FROM renewal_followup_rules r JOIN renewal_followup_revisions v
            ON v.company_id=r.company_id AND v.code=r.code AND v.revision=r.draft_revision WHERE r.company_id=? ORDER BY r.code', [$company]);
    }

    public function save(Access $actor, int $company, string $code, int $expected, array $settings): array
    {
        $actor->allow($company, 'manager');
        $code = Input::key($code, '规则编码', 64);
        $settings = $this->normalize($company, $settings);
        return $this->db->transaction(function () use ($actor, $company, $code, $expected, $settings): array {
            $this->lock($company);
            $rule = $this->db->row('SELECT * FROM renewal_followup_rules WHERE company_id=? AND code=?', [$company, $code]);
            Accounts::checkVersion(['version' => $rule['draft_revision'] ?? 0], $expected);
            $next = $expected + 1;
            if ($rule === null) {
                $this->db->run('INSERT INTO renewal_followup_rules (company_id,code,draft_revision) VALUES (?,?,?)', [$company, $code, $next]);
            } else {
                $this->db->run('UPDATE renewal_followup_rules SET draft_revision=? WHERE company_id=? AND code=?', [$next, $company, $code]);
            }
            $this->db->run('INSERT INTO renewal_followup_revisions (company_id,code,revision,settings,author_id) VALUES (?,?,?,?,?)',
                [$company, $code, $next, Input::json($settings), $actor->userId]);
            return ['code' => $code, 'revision' => $next, 'published_revision' => $rule['published_revision'] ?? null];
        });
    }

    public function publish(Access $actor, int $company, string $code, int $revision, string $action): array
    {
        $actor->allow($company, 'manager');
        $publish = Input::choice($action, '审批结果', ['publish', 'withdraw']) === 'publish';
        return $this->db->transaction(function () use ($actor, $company, $code, $revision, $publish): array {
            $this->lock($company);
            $rule = $this->db->row('SELECT * FROM renewal_followup_rules WHERE company_id=? AND code=?', [$company, $code])
                ?? throw new BusinessError('未找到跟进规则。', 404);
            Accounts::checkVersion(['version' => $publish ? $rule['draft_revision'] : ($rule['published_revision'] ?? 0)], $revision);
            if ($publish && $rule['published_revision'] !== $revision) {
                $this->db->run('UPDATE renewal_followup_revisions SET approved_by=COALESCE(approved_by,?),published_at=COALESCE(published_at,UTC_TIMESTAMP(6))
                    WHERE company_id=? AND code=? AND revision=?', [$actor->userId, $company, $code, $revision]);
            }
            $this->db->run('UPDATE renewal_followup_rules SET published_revision=? WHERE company_id=? AND code=?',
                [$publish ? $revision : null, $company, $code]);
            return ['code' => $code, 'revision' => $revision, 'published_revision' => $publish ? $revision : null];
        });
    }

    public function published(int $company): array
    {
        $rows = $this->db->rows('SELECT v.code,v.revision,v.settings FROM renewal_followup_rules r JOIN renewal_followup_revisions v
            ON v.company_id=r.company_id AND v.code=r.code AND v.revision=r.published_revision WHERE r.company_id=?', [$company]);
        $rules = array_map(self::decode(...), $rows);
        usort($rules, static fn (array $a, array $b): int => [$a['settings']['priority'], $a['code']] <=> [$b['settings']['priority'], $b['code']]);
        return $rules;
    }

    public function preview(Access $actor, int $company, string $code, int $revision, int $after, DateTimeImmutable $now): array
    {
        $actor->allow($company, 'manager');
        $row = $this->db->row('SELECT code,revision,settings FROM renewal_followup_revisions WHERE company_id=? AND code=? AND revision=?',
            [$company, $code, $revision]) ?? throw new BusinessError('未找到跟进规则版本。', 404);
        $rule = self::decode($row);
        $items = [];
        $subs = $this->db->rows('SELECT * FROM subscriptions WHERE company_id=? AND id>? ORDER BY id LIMIT 51', [$company, $after]);
        foreach (array_slice($subs, 0, 50) as $sub) {
            $items[] = $this->evaluate($rule, $sub, $now);
        }
        return ['code' => $code, 'revision' => $revision, 'as_of' => $now->format(DATE_ATOM),
            'items' => $items, 'next_after' => count($subs) > 50 ? $subs[49]['id'] : null];
    }

    public function evaluate(array $rule, array $sub, DateTimeImmutable $now): array
    {
        $settings = $rule['settings'];
        $today = $now->setTimezone(new DateTimeZone($sub['billing_timezone']))->setTime(0, 0);
        $day = $today->format('Y-m-d');
        $stamp = $now->format('Y-m-d H:i:s.u');
        $agreement = $this->db->row('SELECT a.state,w.owner_id,r.state renewal_state,p.state payer_state,
            (v.revision>? AND v.starts_on>=? AND v.decision=\'signed\') renewed_early
            FROM agreements a LEFT JOIN success_assignments w ON w.company_id=a.company_id AND w.agreement_id=a.id
            JOIN agreement_versions v ON v.company_id=a.company_id AND v.agreement_id=a.id AND v.revision=a.active_revision
            JOIN accounts p ON p.company_id=a.company_id AND p.id=?
            LEFT JOIN subscription_renewals r ON r.company_id=a.company_id AND r.agreement_id=a.id AND r.term_end=?
            WHERE a.company_id=? AND a.id=?',
            [$sub['agreement_revision'], $sub['term_end'], $sub['payer_id'], $sub['term_end'], $sub['company_id'], $sub['agreement_id']]);
        $end = $today->modify('+' . $settings['expiry_days'] . ' days')->format('Y-m-d');
        $term = SubscriptionTerms::onDay((new SubscriptionTerms($this->db))->timeline($sub), $day);
        $item = ['subscription_id' => $sub['id'], 'term_end' => $sub['term_end'], 'as_of_day' => $day,
            'rule_code' => $rule['code'], 'rule_revision' => $rule['revision'], 'plan_id' => $term['plan_id'],
            'matched' => false, 'reason' => null];
        $item['reason'] = match (true) {
            ($agreement['state'] ?? 'ended') === 'ended' || in_array($agreement['renewal_state'] ?? null, ['renewed', 'lost'], true) => 'contract_closed',
            (bool) $agreement['renewed_early'] => 'contract_renewed_early',
            $sub['term_end'] <= $day || $sub['term_end'] > $end => 'outside_expiry_window',
            $term['kind'] === 'cancel' || $sub['paid_from'] === null || $sub['paid_from'] > $day => 'inactive_subscription',
            !in_array($term['plan_id'], $settings['plan_ids'], true) => 'plan_excluded',
            $agreement['payer_state'] !== 'active' => 'payer_unavailable',
            $agreement['owner_id'] === null || !$this->eligibleOwner($sub['company_id'], $agreement['owner_id']) => 'owner_missing',
            default => null,
        };
        if ($item['reason'] !== null) {
            return $item;
        }
        $item['usage'] = $this->usage($sub, $settings, $today, $stamp);
        $cutoff = $today->modify('-' . $settings['overdue_days'] . ' days')->format('Y-m-d');
        $bill = $this->db->row("SELECT s.id,s.due_on,DATEDIFF(?,s.due_on) days_overdue,
            s.total_minor-COALESCE((SELECT SUM(p.amount_minor) FROM statement_payments p
                WHERE p.company_id=s.company_id AND p.statement_id=s.id AND p.received_on<=? AND p.recorded_at<=?),0) outstanding_minor
            FROM subscription_statements s WHERE s.company_id=? AND s.subscription_id=? AND s.state='locked'
            AND s.locked_at<=? AND s.due_on<? HAVING outstanding_minor>0 ORDER BY s.due_on,s.id LIMIT 1",
            [$day, $day, $stamp, $sub['company_id'], $sub['id'], $stamp, $cutoff]);
        $item['billing'] = ['status' => $bill === null ? 'clear' : 'matched', 'statement' => $bill];
        $usage = $item['usage']['status'] === 'matched';
        $hit = $settings['conditions'] === 'all' ? $usage && $bill !== null : $usage || $bill !== null;
        if (!$hit) {
            $item['reason'] = 'risk_conditions_clear';
            return $item;
        }
        if (in_array('email', array_column($settings['steps'], 'channel'), true)) {
            $item['reason'] = $this->recipient($sub['company_id'], $sub['payer_id'])['reason'];
        }
        $item['matched'] = $item['reason'] === null;
        return $item;
    }

    public function recipient(int $company, int $payer, bool $lock = false): array
    {
        $account = $this->db->row('SELECT state FROM accounts WHERE company_id=? AND id=?' . ($lock ? ' FOR UPDATE' : ''), [$company, $payer]);
        if (($account['state'] ?? null) !== 'active') {
            return ['email' => null, 'reason' => 'payer_unavailable'];
        }
        $contact = $this->db->row("SELECT c.email FROM contacts c JOIN contact_permissions p ON p.company_id=c.company_id AND p.contact_id=c.id
            WHERE c.company_id=? AND c.account_id=? AND c.email IS NOT NULL AND p.purpose='success' AND p.channel='email' AND p.allowed=1
            ORDER BY c.id LIMIT 1" . ($lock ? ' FOR UPDATE' : ''), [$company, $payer]);
        $addressExists = $contact !== null || $this->db->row('SELECT id FROM contacts WHERE company_id=? AND account_id=? AND email IS NOT NULL LIMIT 1', [$company, $payer]);
        return ['email' => $contact['email'] ?? null,
            'reason' => $contact !== null ? null : ($addressExists ? 'email_permission_missing' : 'contact_missing')];
    }

    public function eligibleOwner(int $company, int $user): bool
    {
        return $this->db->row("SELECT id FROM users u WHERE id=? AND active=1 AND (is_admin=1 OR EXISTS
            (SELECT 1 FROM memberships m WHERE m.user_id=u.id AND m.company_id=? AND m.role='success'))", [$user, $company]) !== null;
    }

    private function usage(array $sub, array $settings, DateTimeImmutable $today, string $stamp): array
    {
        $end = $today->modify('first day of this month');
        $span = '-' . $settings['window_days'] . ' days';
        $middle = $end->modify($span);
        $start = $middle->modify($span);
        $first = $start->format('Y-m-d');
        $split = $middle->format('Y-m-d');
        $until = $end->format('Y-m-d');
        $periods = [];
        for ($month = $start->modify('first day of this month'); $month < $end; $month = $month->modify('+1 month')) {
            $periods[] = $month->format('Y-m');
        }
        $evidence = ['metric' => $settings['metric'], 'baseline_start' => $first, 'recent_start' => $split, 'end_exclusive' => $until,
            'window_days' => $settings['window_days'], 'periods' => $periods, 'status' => 'insufficient', 'baseline_units' => null, 'recent_units' => null];
        $bills = $this->db->rows("SELECT billing_period FROM subscription_statements WHERE company_id=? AND subscription_id=?
            AND state='locked' AND locked_at<=? AND billing_period>=? AND billing_period<? ORDER BY billing_period",
            [$sub['company_id'], $sub['id'], $stamp, $periods[0], $end->format('Y-m')]);
        if ($first < ($sub['paid_from'] ?? $sub['term_start']) || $periods !== array_column($bills, 'billing_period')) {
            return $evidence;
        }
        $units = $this->db->row("SELECT SUM(IF(u.local_date<?,u.units,0)) baseline,SUM(IF(u.local_date>=?,u.units,0)) recent,
            SUM(u.local_date<?) baseline_count,SUM(u.local_date>=?) recent_count
            FROM subscription_usage u JOIN subscription_statements s
                ON s.company_id=u.company_id AND s.subscription_id=u.subscription_id AND s.billing_period=u.billing_period
            WHERE u.company_id=? AND u.subscription_id=? AND u.metric=? AND u.billing_period>=? AND u.billing_period<?
            AND u.local_date>=? AND u.local_date<? AND u.received_at<=s.locked_at",
            [$split, $split, $split, $split, $sub['company_id'], $sub['id'], $settings['metric'], $periods[0], $end->format('Y-m'), $first, $until]);
        $baseline = $evidence['baseline_units'] = (int) $units['baseline'];
        $evidence['recent_units'] = (int) $units['recent'];
        if ($baseline === 0 || (int) $units['recent_count'] === 0) {
            return $evidence;
        }
        $drop = ($baseline - $evidence['recent_units']) / $baseline;
        $evidence['drop_percent'] = round($drop * 100, 2);
        $evidence['status'] = $drop > $settings['drop_percent'] / 100 ? 'matched' : 'clear';
        return $evidence;
    }

    public static function decode(array $row): array
    {
        $row['settings'] = json_decode($row['settings'], true, 16, JSON_THROW_ON_ERROR);
        return $row;
    }

    private function normalize(int $company, array $data): array
    {
        $planIds = $data['plan_ids'] ?? null;
        $steps = $data['steps'] ?? null;
        if ($planIds === null && is_string($data['plan_ids_csv'] ?? null) && strlen($data['plan_ids_csv']) <= 700) {
            $planIds = array_map('trim', explode(',', $data['plan_ids_csv']));
        }
        if ($steps === null && is_string($data['step_lines'] ?? null) && strlen($data['step_lines']) < 120000) {
            $steps = [];
            foreach (preg_split('/\r\n|\n|\r/', trim($data['step_lines'])) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $parts = array_map('trim', explode('|', $line, 4));
                if (count($parts) !== 4) {
                    throw new BusinessError('每个跟进步骤须包含渠道、启动后小时数、标题和正文。');
                }
                $steps[] = array_combine(['channel', 'delay_hours', 'subject', 'body'], $parts);
            }
        }
        if (!is_array($planIds) || !array_is_list($planIds) || count($planIds) < 1 || count($planIds) > 30
            || !is_array($steps) || !array_is_list($steps) || count($steps) < 1 || count($steps) > 12) {
            throw new BusinessError('请选择 1–30 个套餐并配置 1–12 个跟进步骤。');
        }
        $planIds = array_values(array_unique(array_map(static fn ($id): int => Input::id($id, '套餐编号'), $planIds)));
        foreach ($planIds as $plan) {
            if (!$this->db->row('SELECT id FROM subscription_plans WHERE company_id=? AND id=?', [$company, $plan])) {
                throw new BusinessError('套餐须属于当前公司。');
            }
        }
        $timezone = $data['timezone'] ?? null;
        if (!is_string($timezone) || !in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new BusinessError('请选择有效的 IANA 收件时区。');
        }
        foreach (['quiet_start', 'quiet_end'] as $key) {
            if (!is_string($data[$key] ?? null) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $data[$key])) {
                throw new BusinessError('静默时间须采用 HH:MM 格式。');
            }
        }
        $prior = -1;
        foreach ($steps as &$step) {
            if (!is_array($step)) {
                throw new BusinessError('跟进步骤格式无效。');
            }
            $hours = Input::integer($step['delay_hours'] ?? null, '跟进间隔小时', 0, 720);
            if ($hours < $prior) {
                throw new BusinessError('请按触达顺序设置距启动的小时数。');
            }
            $prior = $hours;
            $step = ['channel' => Input::choice($step['channel'] ?? null, '跟进渠道', ['email', 'task']), 'delay_hours' => $hours,
                'subject' => Input::text($step['subject'] ?? null, '标题', 160), 'body' => Input::text($step['body'] ?? null, '正文', 2400)];
        }
        unset($step);
        return ['plan_ids' => $planIds, 'priority' => Input::integer($data['priority'] ?? null, '优先级', 1, 10000),
            'expiry_days' => Input::integer($data['expiry_days'] ?? null, '到期窗口', 1, 120),
            'overdue_days' => Input::integer($data['overdue_days'] ?? null, '账单逾期天数', 0, 365),
            'drop_percent' => Input::integer($data['drop_percent'] ?? null, '用量下降百分比', 1, 99),
            'window_days' => Input::integer($data['window_days'] ?? null, '用量采样天数', 1, 31),
            'metric' => Input::key($data['metric'] ?? null, '用量指标', 64),
            'conditions' => Input::choice($data['conditions'] ?? null, '条件组合', ['any', 'all']),
            'timezone' => $timezone, 'quiet_start' => $data['quiet_start'], 'quiet_end' => $data['quiet_end'], 'steps' => $steps];
    }
}
