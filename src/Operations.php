<?php

declare(strict_types=1);

namespace CustomerSuite;

final class Operations
{
    private const SUBSCRIPTION_OPEN = ['agreement_id:i','agreement_revision:i','line_no:i','plan_id:i','entitlement_rev:i',
        'service_company_id:i','service_account_id:i','seats:i','term_start','term_end','billing_timezone','mode'];

    private const FIELDS = [
        'billing.import-payments' => ['csv:csv'],
        'usage.review' => ['id:i','attempt_id:i','reason'],
        'pilot.backfill' => ['limit:i'],
        'pilot.change' => ['version:n','state'],
        'retention.scan' => ['month'],
        'retention.follow' => ['id:i','version:i','follow_up','reason','forecast'],
        'retention.close' => ['id:i','version:i','outcome','reason','signed_agreement_id:i?'],
        'followup.rule-save' => ['code','version:n','settings:j'],
        'followup.rule-decide' => ['code','version:i','decision'],
        'followup.scan' => ['after:i?'],
        'followup.change' => ['id:i','transition','reason'],
        'billing.batch' => ['period','after:i?'],
        'dispute.raise' => ['id:i','version:i','line_id:i','units:i','reason'],
        'dispute.decide' => ['id:i','version:i','dispute_id:i','dispute_rev:i','decision','reason'],
        'billing.payment' => ['id:i','version:i','receipt_no','received_on','amount'],
        'billing.draft' => ['id:i','period'],
        'billing.lock' => ['id:i','version:i','digest','due_on?'],
        'billing.credit' => ['id:i','usage_id:i','units:i','reason','evidence'],
        'subscription.preview' => ['id:i','version:i','effective_on','kind','plan_id:i?','entitlement_rev:i?','reason'],
        'subscription.amend' => ['id:i','version:i','effective_on','kind','plan_id:i?','entitlement_rev:i?','reason'],
        'subscription.viewer' => ['id:i','user_id:i','allowed:b'],
        'subscription.open' => self::SUBSCRIPTION_OPEN,
        'subscription.open-preview' => self::SUBSCRIPTION_OPEN,
        'subscription.convert' => ['id:i','version:i','paid_from'],
        'plan.publish' => ['code','name','previous_revision:n','effective_on','currency','monthly_fee','service_level','metrics:j'],
        'account.create' => ['name', 'registration_ref?', 'owner_id:i?', 'parent_id:i?', 'parent_company_id:i?'],
        'account.revise' => ['id:i', 'version:i', 'owner_id:i?', 'state?'],
        'account.alias' => ['id:i', 'version:i', 'source', 'external_id'],
        'account.merge' => ['id:i', 'version:i', 'source_id:i', 'source_version:i'],
        'contact.create' => ['account_id:i', 'name', 'job_title', 'email?', 'phone?'],
        'contact.revise' => ['account_id:i', 'id:i', 'version:i', 'name', 'job_title', 'email?', 'phone?'],
        'contact.permission' => ['account_id:i', 'id:i', 'version:i', 'purpose', 'channel', 'allowed:b', 'evidence'],
        'campaign.create' => ['code', 'name', 'channel'],
        'lead.receive' => ['campaign_id:i', 'name', 'email?', 'phone?', 'source', 'external_id', 'occurred_at'],
        'lead.claim' => ['id:i', 'version:i'],
        'lead.reassign' => ['id:i', 'version:i', 'owner_id:i?', 'reason'],
        'lead.qualify' => ['id:i', 'version:i', 'account_id:i', 'next_follow_up'],
        'opportunity.create' => ['account_id:i', 'lead_id:i?', 'lead_version:i?', 'title', 'currency', 'amount', 'expected_close'],
        'opportunity.move' => ['id:i', 'version:i', 'stage', 'decision_contact_id:i?', 'next_follow_up?', 'reason?'],
        'opportunity.products' => ['id:i', 'version:i', 'products:j'],
        'forecast.capture' => ['label', 'period_start', 'period_end'],
        'quote.policy' => ['self_approval_bps:n'],
        'quote.prepare' => ['opportunity_id:i', 'opportunity_version:i', 'version:i?', 'discount_bps:n', 'expires_on', 'terms'],
        'quote.submit' => ['id:i', 'version:i'],
        'quote.decide' => ['id:i', 'version:i', 'decision', 'reason', 'delegation_version:i?'],
        'agreement.sign' => ['id:i', 'version:i', 'scope', 'allocations:j'],
        'agreement.propose' => ['id:i', 'version:i', 'amount', 'starts_on', 'ends_on', 'service_level', 'terms', 'reason'],
        'agreement.decide' => ['id:i', 'version:i', 'decision', 'reason', 'evidence_ref?', 'delegation_version:i?'],
        'review.assign' => ['kind', 'id:i', 'version:i', 'delegate_id:i', 'hours:n'],
        'review.revoke' => ['kind', 'id:i', 'version:i', 'delegation_version:i'],
        'agreement.move' => ['id:i', 'version:i', 'state', 'reason'],
        'handover.open' => ['agreement_id:i', 'agreement_version:i', 'agreement_revision:i', 'owner_id:i', 'contact_id:i', 'scope'],
        'handover.revise' => ['id:i', 'version:i', 'contact_id:i', 'scope'],
        'handover.confirm' => ['id:i', 'version:i', 'side'],
        'handover.assign' => ['id:i', 'version:i', 'owner_id:i', 'reason'],
        'handover.milestone.add' => ['id:i', 'version:i', 'title', 'due_on'],
        'handover.milestone.delay' => ['id:i', 'version:i', 'milestone_id:i', 'due_on', 'impact', 'pending_item'],
        'handover.milestone.complete' => ['id:i', 'version:i', 'milestone_id:i'],
        'handover.issue.add' => ['id:i', 'version:i', 'title'],
        'handover.issue.resolve' => ['id:i', 'version:i', 'issue_id:i', 'resolution'],
        'handover.accept' => ['id:i', 'version:i', 'agreement_revision:i', 'contact_id:i', 'confirmed_at', 'evidence_reference', 'file_name', 'file_base64:f'],
        'service.calendar' => ['code', 'name', 'timezone', 'week:j', 'exceptions:j'],
        'service.policy' => ['service_level', 'effective_from', 'calendar_id:i', 'limits:j', 'pause_for_customer:b'],
        'service.queue' => ['code', 'name'],
        'service.route' => ['category', 'queue_id:i'],
        'service.grant' => ['agreement_id:i', 'user_id:i', 'allowed:b'],
        'ticket.receive' => ['agreement_id:i', 'category', 'priority', 'title', 'description', 'occurred_at', 'source', 'external_id'],
        'asset.terms' => ['agreement_id:i','revision:n','starts_on','ends_on','region','free_visits:n','labor_fee','subscription_id:i?'],
        'asset.register' => ['agreement_id:i','serial_no','region','skill','active_until'],
        'portal.bind' => ['user_id:i','contact_id:i','org_admin:b'],
        'asset.grant' => ['asset_id:i','user_id:i','allowed:b'],
        'portal.repair' => ['asset_id:i','external_id','title','description'],
        'repair.message' => ['ticket_id:i','body','file_name?','file_base64:f?'],
        'field.duty' => ['queue_id:i','supervisor_id:i'],
        'field.shift' => ['engineer_id:i','skill','region','start_at','end_at'],
        'field.schedule' => ['ticket_id:i','engineer_id:i','start_at','end_at','reason?'],
        'field.checkin' => ['ticket_id:i','visit_id:i','place'],
        'field.submit' => ['ticket_id:i','visit_id:i','work_minutes:i','work_notes','parts:j'],
        'field.accept' => ['ticket_id:i','visit_id:i'],
        'field.dispute' => ['ticket_id:i','visit_id:i','reason'],
        'field.review' => ['ticket_id:i','visit_id:i','reason','credit'],
        'field.void' => ['ticket_id:i','reason'],
        'field.attach' => ['agreement_id:i','renewal_id:i','days:i'],
        'ticket.review' => ['id:i', 'version:i', 'decision', 'reason'],
        'ticket.assign' => ['id:i', 'version:i', 'owner_id:i?', 'queue_id:i?', 'reason'],
        'ticket.note' => ['id:i', 'version:i', 'body'],
        'ticket.advance' => ['id:i', 'version:i', 'action', 'reason', 'occurred_at?'],
        'ticket.sweep' => ['occurred_at?'],
        'success.assign' => ['agreement_id:i', 'agreement_version:i', 'assignment_version:i?', 'owner_id:i', 'reason'],
        'success.health' => ['agreement_id:i'],
        'renewal.scan' => ['as_of?', 'window_days:n?'],
        'renewal.follow-up' => ['id:i', 'version:i', 'next_follow_up', 'reason'],
        'renewal.decide' => ['id:i', 'version:i', 'outcome', 'code', 'reason', 'evidence_ref?'],
        'outreach.queue' => ['id:i', 'version:i', 'contact_id:i', 'channel', 'message'],
        'outreach.process' => ['id:i', 'version:i'],
        'outreach.cancel' => ['id:i', 'version:i', 'reason'],
        'report.fx' => ['rate_date', 'source', 'rates:j'],
        'report.capture' => ['label', 'as_of?', 'cohort_start?', 'fx_set_id:i', 'company_ids:j?'],
        'batch.create' => ['kind', 'items:v', 'owner_id:i?', 'reason?'],
        'batch.retry' => ['id:i', 'items:v'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public function execute(Access $actor, int $companyId, string $action, string $requestKey, array $input): array
    {
        $data = $this->normalize($action, $input);
        if ($action==='portal.repair') {
            (new ServiceAssets($this->db))->portalAsset($actor,$companyId,$data['asset_id']);
        }
        return (new Receipts($this->db))->run(
            $actor, $companyId, $requestKey, $action, $data,
            fn (): array => $this->dispatch($actor, $companyId, $action, $data),
        );
    }

    private function dispatch(Access $actor, int $companyId, string $action, array $data): array
    {
        return match ($action) {
            'asset.terms' => (new ServiceAssets($this->db))->terms($actor,$companyId,$data),
            'asset.register' => (new ServiceAssets($this->db))->register($actor,$companyId,$data),
            'portal.bind' => (new ServiceAssets($this->db))->contact($actor,$companyId,$data),
            'asset.grant' => (new ServiceAssets($this->db))->grant($actor,$companyId,$data),
            'portal.repair' => (new ServiceTickets($this->db))->portalRepair($actor,$companyId,$data),
            'repair.message' => (new RepairPortal($this->db))->message($actor,$companyId,$data),
            'field.duty' => (new FieldVisits($this->db))->duty($actor,$companyId,$data),
            'field.shift' => (new FieldVisits($this->db))->shift($actor,$companyId,$data),
            'field.schedule' => (new FieldVisits($this->db))->schedule($actor,$companyId,$data),
            'field.checkin', 'field.submit' => (new FieldVisits($this->db))->engineer($actor,$companyId,$data,$action==='field.submit'),
            'field.accept','field.dispute','field.review','field.void' => (new FieldBilling($this->db))->decide($actor,$companyId,$action,$data),
            'field.attach' => (new FieldReview($this->db))->attach($actor,$companyId,$data),
            'billing.import-payments' => (new BillingReview($this->db))->importPayments($actor,$companyId,$data['csv']),
            'usage.review' => (new UsageEvents($this->db))->review($actor,$companyId,$data),
            'pilot.backfill' => (new SubscriptionPilot($this->db))->backfill($actor,$companyId,$data['limit']),
            'pilot.change' => (new SubscriptionPilot($this->db))->change($actor,$companyId,$data['version'],$data['state']),
            'retention.scan' => (new SubscriptionRenewals($this->db))->scan($actor,$companyId,$data['month']),
            'retention.follow','retention.close' => (new SubscriptionRenewals($this->db))->change($actor,$companyId,$data,$action),
            'followup.rule-save' => (new RenewalFollowupRules($this->db))->save($actor,$companyId,$data['code'],$data['version'],$data['settings']),
            'followup.rule-decide' => (new RenewalFollowupRules($this->db))->publish($actor,$companyId,$data['code'],$data['version'],$data['decision']),
            'followup.scan' => (new RenewalFollowups($this->db))->scan($actor,$companyId,$data['after'] ?? 0,RenewalFollowups::clock()),
            'followup.change' => (new RenewalFollowups($this->db))->change($actor,$companyId,$data['id'],$data['transition'],$data['reason'],RenewalFollowups::clock()),
            'billing.batch' => (new SubscriptionBilling($this->db))->batch($actor,$companyId,$data['period'],$data['after'] ?? 0),
            'dispute.raise' => (new BillingReview($this->db))->raise($actor,$companyId,$data),
            'dispute.decide' => (new BillingReview($this->db))->decide($actor,$companyId,$data),
            'billing.payment' => (new BillingReview($this->db))->payment($actor,$companyId,$data),
            'billing.draft' => (new SubscriptionBilling($this->db))->draft($actor,$companyId,$data['id'],$data['period']),
            'billing.lock' => (new SubscriptionBilling($this->db))->lock($actor,$companyId,$data),
            'billing.credit' => (new SubscriptionBilling($this->db))->credit($actor,$companyId,$data),
            'subscription.preview','subscription.amend' => (new SubscriptionTerms($this->db))->change($actor,$companyId,$data,$action==='subscription.preview'),
            'subscription.viewer' => (new Subscriptions($this->db))->grantViewer($actor,$companyId,$data),
            'subscription.open' => (new Subscriptions($this->db))->open($actor,$companyId,$data),
            'subscription.open-preview' => (new Subscriptions($this->db))->open($actor,$companyId,$data, preview: true),
            'subscription.convert' => (new Subscriptions($this->db))->convert($actor,$companyId,$data),
            'plan.publish' => (new SubscriptionPlans($this->db))->publish($actor, $companyId, $data),
            'account.create' => (new Accounts($this->db))->create($actor, $companyId, $data),
            'account.revise' => (new Accounts($this->db))->revise($actor, $companyId, $data['id'], $data['version'],
                $data['owner_id'] ?? null, $data['state'] ?? null),
            'account.alias' => (new Accounts($this->db))->addAlias($actor, $companyId, $data['id'], $data['version'],
                $data['source'], $data['external_id']),
            'account.merge' => (new Accounts($this->db))->merge($actor, $companyId, $data['id'], $data['version'],
                $data['source_id'], $data['source_version']),
            'contact.create' => (new Contacts($this->db))->save($actor, $companyId, $data['account_id'], $data),
            'contact.revise' => (new Contacts($this->db))->save($actor, $companyId, $data['account_id'], $data, $data['id']),
            'contact.permission' => (new Contacts($this->db))->permission($actor, $companyId, $data['account_id'],
                $data['id'], $data['version'], $data),
            'campaign.create' => (new Campaigns($this->db))->create($actor, $companyId, $data),
            'lead.receive' => (new LeadIntake($this->db))->receive($actor, $companyId, $data),
            'lead.claim' => (new Leads($this->db))->claim($actor, $companyId, $data['id'], $data['version']),
            'lead.reassign' => (new Leads($this->db))->reassign($actor, $companyId, $data['id'], $data['version'],
                $data['owner_id'] ?? null, $data['reason']),
            'lead.qualify' => (new Leads($this->db))->qualify($actor, $companyId, $data['id'], $data['version'],
                $data['account_id'], $data['next_follow_up']),
            'opportunity.create' => (new Opportunities($this->db))->create($actor, $companyId, $data),
            'opportunity.move' => (new Opportunities($this->db))->move($actor, $companyId, $data['id'], $data['version'], $data),
            'opportunity.products' => (new Opportunities($this->db))->updateProducts($actor, $companyId,
                $data['id'], $data['version'], $data['products']),
            'forecast.capture' => (new Forecasts($this->db))->capture($actor, $companyId, $data),
            'quote.policy' => (new Quotes($this->db))->setPolicy($actor, $companyId, $data['self_approval_bps']),
            'quote.prepare' => (new Quotes($this->db))->prepare($actor, $companyId, $data),
            'quote.submit' => (new Quotes($this->db))->submit($actor, $companyId, $data['id'], $data['version']),
            'quote.decide' => (new Quotes($this->db))->decide($actor, $companyId, $data['id'], $data['version'],
                $data['decision'], $data['reason'], $data['delegation_version'] ?? null),
            'agreement.sign' => (new Agreements($this->db))->sign($actor, $companyId, $data['id'], $data['version'], $data),
            'agreement.propose' => (new Agreements($this->db))->propose($actor, $companyId, $data['id'], $data['version'], $data),
            'agreement.decide' => (new Agreements($this->db))->decide($actor, $companyId, $data['id'], $data['version'], $data),
            'review.assign', 'review.revoke' => (new ReviewDelegations($this->db))->change($actor, $companyId, $action, $data),
            'agreement.move' => (new Agreements($this->db))->move($actor, $companyId, $data['id'], $data['version'], $data['state'], $data['reason']),
            'handover.open' => (new Handovers($this->db))->open($actor, $companyId, $data),
            'handover.revise' => (new Handovers($this->db))->revise($actor, $companyId, $data['id'], $data['version'], $data),
            'handover.confirm' => (new Handovers($this->db))->confirm($actor, $companyId, $data['id'], $data['version'], $data['side']),
            'handover.assign' => (new Handovers($this->db))->assign($actor, $companyId, $data['id'], $data['version'], $data['owner_id'], $data['reason']),
            'handover.milestone.add', 'handover.milestone.delay', 'handover.milestone.complete', 'handover.issue.add', 'handover.issue.resolve' =>
                (new Handovers($this->db))->updateDelivery($actor, $companyId, $data['id'], $data['version'], $action, $data),
            'handover.accept' => (new Handovers($this->db))->accept($actor, $companyId, $data['id'], $data['version'], $data),
            'service.calendar' => (new ServiceSettings($this->db))->calendar($actor, $companyId, $data),
            'service.policy' => (new ServiceSettings($this->db))->policy($actor, $companyId, $data),
            'service.queue' => (new ServiceSettings($this->db))->queue($actor, $companyId, $data),
            'service.route' => (new ServiceSettings($this->db))->route($actor, $companyId, $data),
            'service.grant' => (new ServiceSettings($this->db))->grant($actor, $companyId, $data['agreement_id'], $data['user_id'], $data['allowed']),
            'ticket.receive' => (new ServiceTickets($this->db))->receive($actor, $companyId, $data),
            'ticket.review' => (new ServiceTickets($this->db))->review($actor, $companyId, $data['id'], $data['version'], $data),
            'ticket.assign' => (new ServiceTickets($this->db))->assign($actor, $companyId, $data['id'], $data['version'], $data),
            'ticket.note' => (new ServiceTickets($this->db))->note($actor, $companyId, $data['id'], $data['version'], $data['body']),
            'ticket.advance' => (new ServiceTickets($this->db))->advance($actor, $companyId, $data['id'], $data['version'], $data),
            'ticket.sweep' => (new ServiceTickets($this->db))->sweep($actor, $companyId, $data['occurred_at'] ?? null),
            'success.assign' => (new SuccessContracts($this->db))->assign($actor, $companyId, $data),
            'success.health' => (new HealthSnapshots($this->db))->capture($actor, $companyId, $data['agreement_id']),
            'renewal.scan' => (new Renewals($this->db))->scan($actor, $companyId, $data),
            'renewal.follow-up' => (new Renewals($this->db))->followUp($actor, $companyId, $data),
            'renewal.decide' => (new Renewals($this->db))->decide($actor, $companyId, $data),
            'outreach.queue' => (new Outreach($this->db))->queue($actor, $companyId, $data),
            'outreach.process' => (new Outreach($this->db))->process($actor, $companyId, $data),
            'outreach.cancel' => (new Outreach($this->db))->cancel($actor, $companyId, $data),
            'report.fx' => (new ReportRates($this->db))->create($actor, $companyId, $data),
            'report.capture' => (new ReportCapture($this->db))->capture($actor, $companyId, $data),
            'batch.create' => (new BatchJobs($this->db))->create($actor, $companyId, $data),
            'batch.retry' => (new BatchJobs($this->db))->retry($actor, $companyId, $data),
        };
    }

    private function normalize(string $action, array $input): array
    {
        $fields = self::FIELDS[$action] ?? throw new BusinessError('未找到操作。', 404);
        $data = [];
        foreach ($fields as $definition) {
            $optional = str_ends_with($definition, '?');
            [$name, $type] = array_pad(explode(':', rtrim($definition, '?'), 2), 2, 's');
            $value = $input[$name] ?? null;
            unset($input[$name]);
            if ($optional && ($value === null || (is_string($value) && trim($value) === ''))) {
                continue;
            }
            $data[$name] = match ($type) {
                'csv' => is_string($value) ? $value : throw new BusinessError('缺少回执 CSV。'),
                'i' => Input::id($value, $name),
                'n' => Input::integer($value, $name, 0, 10000),
                'f' => Evidence::encoded($value),
                'b' => match ($value) {
                    true, '1' => true,
                    false, '0' => false,
                    default => throw new BusinessError('请选择同意或撤回。'),
                },
                'j' => self::structured($value, $name),
                'v' => BatchJobs::selection(self::structured($value, $name)),
                default => Input::text($value, $name, 4096),
            };
        }
        if ($input !== []) {
            throw new BusinessError('操作包含未定义的字段。');
        }
        return $data;
    }

    private static function structured(mixed $input, string $name): array
    {
        if (is_string($input)) {
            try {
                $input = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new BusinessError($name . ' 须为有效 JSON。');
            }
        }
        return is_array($input) ? $input : throw new BusinessError($name . ' 须为数组。');
    }
}
