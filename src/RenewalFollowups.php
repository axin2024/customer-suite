<?php

declare(strict_types=1);

namespace CustomerSuite;

use DateTimeImmutable;
use DateTimeZone;

final class RenewalFollowups
{
    private readonly RenewalFollowupRules $rules;

    public function __construct(private readonly Database $db)
    {
        $this->rules = new RenewalFollowupRules($db);
    }

    public static function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function scan(Access $actor, int $company, int $after, DateTimeImmutable $now): array
    {
        $actor->allow($company, 'manager');
        return $this->db->transaction(function () use ($actor, $company, $after, $now): array {
            $this->rules->lock($company);
            (new SubscriptionPilot($this->db))->accepting($company);
            $rules = $this->rules->published($company);
            if ($rules === []) {
                return ['items' => [], 'next_after' => null];
            }
            $maxDays = max(array_map(static fn (array $rule): int => $rule['settings']['expiry_days'], $rules));
            $subs = $this->db->rows('SELECT s.* FROM subscriptions s WHERE s.company_id=? AND s.id>? AND s.term_end BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM renewal_followup_sequences q WHERE q.company_id=s.company_id AND q.subscription_id=s.id AND q.term_end=s.term_end)
                ORDER BY s.id LIMIT 51',
                [$company, $after, $now->modify('-1 day')->format('Y-m-d'), $now->modify('+' . ($maxDays + 1) . ' days')->format('Y-m-d')]);
            $items = [];
            foreach (array_slice($subs, 0, 50) as $sub) {
                foreach ($rules as $rule) {
                    $evidence = $this->rules->evaluate($rule, $sub, $now);
                    if (!$evidence['matched']) {
                        continue;
                    }
                    $renewal = (new SubscriptionRenewals($this->db))->ensureCycle($actor, $company, $sub['agreement_id'], $sub['term_end']);
                    $actual = (new Subscriptions($this->db))->subject($company, $sub['id'], true);
                    $evidence = $this->rules->evaluate($rule, $actual, $now);
                    if ($renewal !== null && $actual['term_end'] === $sub['term_end'] && $evidence['matched']) {
                        $items[] = $this->start($actual, $rule, $renewal, $evidence, $now);
                        break;
                    }
                }
            }
            return ['items' => $items, 'next_after' => count($subs) > 50 ? $subs[49]['id'] : null];
        });
    }

    private function start(array $sub, array $rule, array $renewal, array $evidence, DateTimeImmutable $now): array
    {
        $stamp = $now->format('Y-m-d H:i:s.u');
        $id = $this->db->insert('INSERT INTO renewal_followup_sequences
            (company_id,subscription_id,renewal_id,term_end,rule_code,rule_revision,evidence,forecast_minor,currency,started_at,changed_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$sub['company_id'], $sub['id'], $renewal['renewal_id'], $sub['term_end'], $rule['code'],
            $rule['revision'], Input::json($evidence), $renewal['forecast_minor'], $renewal['currency'], $stamp, $stamp]);
        foreach ($rule['settings']['steps'] as $offset => $step) {
            $due = $now->modify('+' . $step['delay_hours'] . ' hours');
            if ($step['channel'] === 'email') {
                $due = self::nextSend($due, $rule['settings']);
            }
            $this->db->insert('INSERT INTO renewal_followup_steps (company_id,sequence_id,position,channel,request_key,scheduled_at)
                VALUES (?,?,?,?,?,?)', [$sub['company_id'], $id, $offset + 1, $step['channel'], bin2hex(random_bytes(32)), $due->format('Y-m-d H:i:s.u')]);
        }
        return ['id' => $id, 'subscription_id' => $sub['id'], 'renewal_id' => $renewal['renewal_id'], 'rule' => $rule['code'], 'revision' => $rule['revision']];
    }

    public function advance(Access $actor, int $company, ?DateTimeImmutable $now = null, ?callable $gateway = null): array
    {
        $actor->allow($company, 'manager');
        $gateway ??= (new RenewalMailGateway())->request(...);
        $stamp = ($now ?? self::clock())->format('Y-m-d H:i:s.u');
        $rows = $this->db->rows("SELECT s.id FROM renewal_followup_steps s JOIN renewal_followup_sequences q ON q.company_id=s.company_id AND q.id=s.sequence_id
            WHERE s.company_id=? AND (s.state='unconfirmed' AND s.next_check_at<=? OR
                s.state='pending' AND s.scheduled_at<=? AND q.state='running' AND NOT EXISTS
                (SELECT 1 FROM renewal_followup_steps prior WHERE prior.company_id=s.company_id AND prior.sequence_id=s.sequence_id
                    AND prior.position<s.position AND prior.state IN ('pending','unconfirmed')))
            ORDER BY COALESCE(s.next_check_at,s.scheduled_at),s.id LIMIT 30", [$company, $stamp, $stamp]);
        $items = [];
        foreach ($rows as $row) {
            $claimed = $this->db->transaction(fn (): ?array => $this->claim($actor, $company, $row['id'], $now ?? self::clock()));
            if ($claimed === null) {
                continue;
            }
            $items[] = isset($claimed['action'])
                ? $this->db->transaction(fn (): array => $this->dispatch($actor, $company, $row['id'], $now ?? self::clock(), $claimed, $gateway))
                : $claimed;
        }
        return ['items' => $items];
    }

    private function claim(Access $actor, int $company, int $id, DateTimeImmutable $now): ?array
    {
        $this->rules->lock($company);
        [$step, $seq] = $this->job($company, $id);
        $stamp = $now->format('Y-m-d H:i:s.u');
        $lease = $now->modify('+1 minute')->format('Y-m-d H:i:s.u');
        if ($step['state'] === 'unconfirmed' && $step['next_check_at'] <= $stamp) {
            $this->db->run('UPDATE renewal_followup_steps SET next_check_at=? WHERE company_id=? AND id=?', [$lease, $company, $id]);
            return ['action' => 'lookup', 'lease' => $lease];
        }
        if ($step['state'] !== 'pending' || $step['scheduled_at'] > $stamp || $seq['state'] !== 'running'
            || $this->db->row("SELECT id FROM renewal_followup_steps WHERE company_id=? AND sequence_id=? AND position<? AND state IN ('pending','unconfirmed') LIMIT 1",
                [$company, $seq['id'], $step['position']])) {
            return null;
        }
        $live = $this->live($actor, $company, $seq, $now);
        if ($live['reason'] !== null) {
            $this->stop($company, $seq['id'], 'suppressed', $live['reason'], $stamp);
            return ['id' => $id, 'state' => 'cancelled', 'reason' => $live['reason']];
        }
        $template = $live['settings']['steps'][$step['position'] - 1];
        if ($step['channel'] === 'task') {
            $this->task($company, $seq['id'], $step['position'], $template['subject'], $template['body'], $stamp);
            $this->mark($company, $id, 'task', $stamp);
            $this->finish($company, $seq['id'], $stamp);
            return ['id' => $id, 'state' => 'task'];
        }
        $next = self::nextSend($now, $live['settings'])->format('Y-m-d H:i:s.u');
        if ($next > $stamp) {
            $this->db->run('UPDATE renewal_followup_steps SET scheduled_at=? WHERE company_id=? AND id=?', [$next, $company, $id]);
            return ['id' => $id, 'state' => 'pending', 'scheduled_at' => $next];
        }
        $this->db->run("UPDATE renewal_followup_steps SET state='unconfirmed',recipient_hash=?,next_check_at=? WHERE company_id=? AND id=?",
            [hash('sha256', $live['email']), $lease, $company, $id]);
        return ['action' => 'send', 'lease' => $lease];
    }

    private function dispatch(Access $actor, int $company, int $id, DateTimeImmutable $now, array $claim, callable $gateway): array
    {
        $this->rules->lock($company);
        [$step, $seq] = $this->job($company, $id);
        if ($step['state'] !== 'unconfirmed' || $step['next_check_at'] !== $claim['lease']) {
            return ['id' => $id, 'state' => $step['state']];
        }
        $stamp = $now->format('Y-m-d H:i:s.u');
        $payload = ['idempotency_key' => $step['request_key']];
        if ($claim['action'] === 'send') {
            $live = $seq['state'] === 'running' ? $this->live($actor, $company, $seq, $now) : ['reason' => 'sequence_stopped'];
            if ($live['reason'] !== null) {
                $this->mark($company, $id, 'cancelled', $stamp, reason: $live['reason']);
                if ($seq['state'] === 'running') {
                    $this->stop($company, $seq['id'], 'suppressed', $live['reason'], $stamp);
                }
                return ['id' => $id, 'state' => 'cancelled'];
            }
            $template = $live['settings']['steps'][$step['position'] - 1];
            $next = self::nextSend($now, $live['settings'])->format('Y-m-d H:i:s.u');
            if ($next > $stamp || !hash_equals($step['recipient_hash'], hash('sha256', $live['email']))) {
                $this->db->run("UPDATE renewal_followup_steps SET state='pending',recipient_hash=NULL,next_check_at=NULL,scheduled_at=?
                    WHERE company_id=? AND id=?", [$next, $company, $id]);
                return ['id' => $id, 'state' => 'pending', 'scheduled_at' => $next];
            }
            $payload += ['channel' => 'email', 'address' => $live['email'], 'subject' => $template['subject'], 'message' => $template['body']];
        }
        $receipt = $gateway($claim['action'], $payload);
        if ($receipt['state'] === 'accepted') {
            $this->mark($company, $id, 'delivered', $stamp, $receipt['reference']);
            $this->finish($company, $seq['id'], $stamp);
            return ['id' => $id, 'state' => 'delivered', 'reference' => $receipt['reference']];
        }
        if ($receipt['state'] === 'not_accepted' || ($receipt['state'] === 'unconfigured' && $claim['action'] === 'send')) {
            if ($seq['state'] === 'running') {
                $this->db->run("UPDATE renewal_followup_steps SET state='pending',recipient_hash=NULL,next_check_at=NULL,scheduled_at=?,reason=?
                    WHERE company_id=? AND id=?", [$claim['lease'], $receipt['state'], $company, $id]);
                return ['id' => $id, 'state' => 'pending', 'reason' => $receipt['state']];
            }
            $this->mark($company, $id, 'cancelled', $stamp, reason: 'sequence_stopped');
            return ['id' => $id, 'state' => 'cancelled'];
        }
        return ['id' => $id, 'state' => 'unconfirmed'];
    }

    private function live(Access $actor, int $company, array $seq, DateTimeImmutable $now): array
    {
        $pilot = $this->db->row('SELECT state FROM subscription_pilots WHERE company_id=? FOR SHARE', [$company]);
        if (($pilot['state'] ?? null) !== 'active') {
            return ['reason' => 'subscription_pilot_stopped'];
        }
        $sub = (new Subscriptions($this->db))->subject($company, $seq['subscription_id']);
        (new SuccessContracts($this->db))->lock($actor, $company, $sub['agreement_id'], requireAssigned: false);
        $sub = (new Subscriptions($this->db))->subject($company, $seq['subscription_id'], true);
        if ($sub['term_end'] !== $seq['term_end']) {
            return ['reason' => 'term_changed'];
        }
        foreach ($this->rules->published($company) as $rule) {
            if ($rule['code'] !== $seq['rule_code']) {
                continue;
            }
            if ($rule['revision'] !== $seq['rule_revision']) {
                break;
            }
            $risk = $this->rules->evaluate($rule, $sub, $now);
            if (!$risk['matched']) {
                return ['reason' => $risk['reason']];
            }
            $needsEmail = in_array('email', array_column($rule['settings']['steps'], 'channel'), true);
            $recipient = $needsEmail ? $this->rules->recipient($company, $sub['payer_id'], true) : ['email' => null, 'reason' => null];
            return $recipient + ['settings' => $rule['settings']];
        }
        return ['reason' => 'rule_changed'];
    }

    public function reply(array $event, DateTimeImmutable $now): array
    {
        $key = Input::key($event['idempotency_key'] ?? null, '渠道请求标识', 64);
        $eventId = Input::key($event['event_id'] ?? null, '回复标识', 128);
        $reference = Input::key($event['reference'] ?? null, '渠道回执编号', 160);
        $sender = Input::email($event['from'] ?? null) ?? throw new BusinessError('请提供回复人。');
        $occurred = Input::instant($event['occurred_at'] ?? null);
        if ($occurred > $now->modify('+1 minute')->format('Y-m-d H:i:s.u')) {
            throw new BusinessError('回复时间晚于当前时钟。');
        }
        $subject = $this->db->row('SELECT company_id,id FROM renewal_followup_steps WHERE request_key=?', [$key])
            ?? throw new BusinessError('未找到渠道回执。', 404);
        $company = $subject['company_id'];
        $stamp = $now->format('Y-m-d H:i:s.u');
        $digest = Input::digest([$key, $reference, $sender, $occurred]);
        return $this->db->transaction(function () use ($company, $subject, $eventId, $digest, $reference, $sender, $occurred, $stamp): array {
            $this->rules->lock($company);
            [$step, $seq] = $this->job($company, $subject['id']);
            $prior = $this->db->row('SELECT digest FROM renewal_followup_replies WHERE company_id=? AND event_id=?', [$company, $eventId]);
            if ($prior !== null) {
                if (!hash_equals($prior['digest'], $digest)) {
                    throw new BusinessError('回复标识已用于不同内容。', 409);
                }
                return ['accepted' => true, 'duplicate' => true];
            }
            if (!in_array($step['state'], ['delivered', 'unconfirmed'], true) || $step['recipient_hash'] === null
                || !hash_equals($step['recipient_hash'], hash('sha256', $sender)) || $occurred < $seq['started_at']
                || ($step['provider_ref'] !== null && $step['provider_ref'] !== $reference)) {
                throw new BusinessError('未找到匹配的邮件触达。', 404);
            }
            if ($step['state'] === 'unconfirmed') {
                $this->mark($company, $step['id'], 'delivered', $stamp, $reference);
            }
            $this->db->run('INSERT INTO renewal_followup_replies (company_id,step_id,event_id,digest,occurred_at,received_at) VALUES (?,?,?,?,?,?)',
                [$company, $step['id'], $eventId, $digest, $occurred, $stamp]);
            if ($seq['state'] !== 'closed') {
                $this->stop($company, $seq['id'], 'takeover', 'customer_reply', $stamp);
                $this->task($company, $seq['id'], 0, '客户回复待接管', '查看邮件线程和续约案件，确认后续方案。', $stamp);
            }
            return ['accepted' => true, 'duplicate' => false];
        });
    }

    public function change(Access $actor, int $company, int $id, string $action, string $reason, DateTimeImmutable $now): array
    {
        $action = Input::choice($action, '跟进操作', ['pause', 'resume', 'takeover', 'close']);
        $reason = Input::text($reason, '操作原因', 400);
        return $this->db->transaction(function () use ($actor, $company, $id, $action, $reason, $now): array {
            $this->rules->lock($company);
            $seq = $this->sequence($company, $id);
            $case = $this->db->row('SELECT agreement_id FROM subscription_renewals WHERE company_id=? AND id=?', [$company, $seq['renewal_id']]);
            (new SuccessContracts($this->db))->lock($actor, $company, $case['agreement_id'], requireAssigned: false);
            $allowed = match ($action) {
                'pause' => ['running'],
                'resume' => ['paused'],
                'takeover' => ['running', 'paused', 'finished', 'suppressed'],
                'close' => ['running', 'paused', 'takeover', 'finished', 'suppressed'],
            };
            if (!in_array($seq['state'], $allowed, true)) {
                throw new BusinessError('当前跟进状态不允许此操作。', 409);
            }
            $stamp = $now->format('Y-m-d H:i:s.u');
            $state = match ($action) {'pause' => 'paused', 'resume' => 'running', 'takeover' => 'takeover', 'close' => 'closed'};
            if ($action === 'takeover' || $action === 'close') {
                $this->stop($company, $id, $state, $reason, $stamp);
            } else {
                $this->db->run('UPDATE renewal_followup_sequences SET state=?,reason=?,changed_at=? WHERE company_id=? AND id=?',
                    [$state, $reason, $stamp, $company, $id]);
            }
            if ($action === 'takeover') {
                $this->task($company, $id, 0, '人工接手续约', $reason, $stamp);
            }
            if ($action === 'close') {
                $this->db->run('UPDATE renewal_followup_tasks SET closed_at=? WHERE company_id=? AND sequence_id=? AND closed_at IS NULL', [$stamp, $company, $id]);
            }
            return ['id' => $id, 'agreement_id' => $case['agreement_id'], 'state' => $state, 'reason' => $reason];
        });
    }

    public function forCase(int $company, int $id, int $after = 0): array
    {
        $rows = $this->db->rows('SELECT * FROM renewal_followup_sequences WHERE company_id=? AND renewal_id=? AND id>? ORDER BY id LIMIT 21', [$company, $id, $after]);
        $items = array_slice($rows, 0, 20);
        foreach ($items as &$row) {
            $row['evidence'] = json_decode($row['evidence'], true, 16, JSON_THROW_ON_ERROR);
            $row['steps'] = $this->db->rows('SELECT s.id,s.position,s.channel,s.state,s.scheduled_at,s.confirmed_at,s.provider_ref,s.reason,
                (SELECT MIN(r.occurred_at) FROM renewal_followup_replies r WHERE r.company_id=s.company_id AND r.step_id=s.id) first_reply_at,
                (SELECT COUNT(*) FROM renewal_followup_replies r WHERE r.company_id=s.company_id AND r.step_id=s.id) reply_count
                FROM renewal_followup_steps s WHERE s.company_id=? AND s.sequence_id=? ORDER BY s.position', [$company, $row['id']]);
            $row['tasks'] = $this->db->rows('SELECT position,title,body,opened_at,closed_at FROM renewal_followup_tasks WHERE company_id=? AND sequence_id=?
                ORDER BY opened_at,position', [$company, $row['id']]);
        }
        return ['items' => $items, 'next_after' => count($rows) > 20 ? $items[19]['id'] : null];
    }

    public function closeCase(int $company, int $renewal, string $state, string $stamp): void
    {
        $this->db->run("UPDATE renewal_followup_steps s JOIN renewal_followup_sequences q ON q.company_id=s.company_id AND q.id=s.sequence_id
            SET s.state='cancelled',s.reason=?,s.confirmed_at=? WHERE q.company_id=? AND q.renewal_id=? AND s.state='pending'",
            [$state, $stamp, $company, $renewal]);
        $this->db->run('UPDATE renewal_followup_tasks t JOIN renewal_followup_sequences q ON q.company_id=t.company_id AND q.id=t.sequence_id
            SET t.closed_at=? WHERE q.company_id=? AND q.renewal_id=? AND t.closed_at IS NULL', [$stamp, $company, $renewal]);
        $this->db->run("UPDATE renewal_followup_sequences SET state='closed',reason=?,changed_at=?
            WHERE company_id=? AND renewal_id=? AND state<>'closed'", [$state, $stamp, $company, $renewal]);
    }

    private function sequence(int $company, int $id): array
    {
        return $this->db->row('SELECT * FROM renewal_followup_sequences WHERE company_id=? AND id=?', [$company, $id])
            ?? throw new BusinessError('未找到续约跟进。', 404);
    }

    private function job(int $company, int $id): array
    {
        $step = $this->db->row('SELECT * FROM renewal_followup_steps WHERE company_id=? AND id=?', [$company, $id])
            ?? throw new BusinessError('未找到触达步骤。', 404);
        return [$step, $this->sequence($company, $step['sequence_id'])];
    }

    private function mark(int $company, int $id, string $state, string $stamp, ?string $reference = null, ?string $reason = null): void
    {
        $this->db->run('UPDATE renewal_followup_steps SET state=?,confirmed_at=?,provider_ref=?,next_check_at=NULL,reason=? WHERE company_id=? AND id=?',
            [$state, $stamp, $reference, $reason, $company, $id]);
    }

    private function task(int $company, int $sequence, int $position, string $title, string $body, string $stamp): void
    {
        $this->db->run('INSERT INTO renewal_followup_tasks (company_id,sequence_id,position,title,body,opened_at) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE position=position', [$company, $sequence, $position, $title, $body, $stamp]);
    }

    private function stop(int $company, int $sequence, string $state, string $reason, string $stamp): void
    {
        $this->db->run('UPDATE renewal_followup_sequences SET state=?,reason=?,changed_at=? WHERE company_id=? AND id=?',
            [$state, $reason, $stamp, $company, $sequence]);
        $this->db->run("UPDATE renewal_followup_steps SET state='cancelled',reason=?,confirmed_at=? WHERE company_id=? AND sequence_id=? AND state='pending'",
            [$reason, $stamp, $company, $sequence]);
    }

    private function finish(int $company, int $sequence, string $stamp): void
    {
        $this->db->run("UPDATE renewal_followup_sequences q SET state='finished',changed_at=? WHERE q.company_id=? AND q.id=? AND q.state='running'
            AND NOT EXISTS (SELECT 1 FROM renewal_followup_steps s WHERE s.company_id=q.company_id AND s.sequence_id=q.id AND s.state IN ('pending','unconfirmed'))",
            [$stamp, $company, $sequence]);
    }

    private static function nextSend(DateTimeImmutable $at, array $settings): DateTimeImmutable
    {
        $local = $at->setTimezone(new DateTimeZone($settings['timezone']));
        $clock = $local->format('H:i');
        [$start, $end] = [$settings['quiet_start'], $settings['quiet_end']];
        if ($start === $end || ($start < $end ? ($clock < $start || $clock >= $end) : ($clock < $start && $clock >= $end))) {
            return $at;
        }
        if ($start > $end && $clock >= $start) {
            $local = $local->modify('+1 day');
        }
        [$hour, $minute] = array_map('intval', explode(':', $end));
        return $local->setTime($hour, $minute)->setTimezone(new DateTimeZone('UTC'));
    }
}
