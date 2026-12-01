<?php

declare(strict_types=1);

namespace CustomerSuite;

final class ServiceAssets
{
    public function __construct(private readonly Database $db)
    {
    }

    public function terms(Access $actor, int $company, array $data): array
    {
        $actor->allow($company, 'manager', 'sales');
        return $this->db->transaction(function () use ($actor, $company, $data): array {
            $agreement = $this->managedContract($actor, $company, $data['agreement_id']);
            $signed = (new Agreements($this->db))->revision($company, $agreement['id'], $agreement['active_revision']);
            $start = Input::date($data['starts_on']);
            $end = Input::date($data['ends_on']);
            if ($start > $end || $start < $signed['starts_on'] || $end > $signed['ends_on'] || $agreement['state'] === 'ended') {
                throw new BusinessError('权益期限必须落在已签合同的有效期内。');
            }
            $prior = $this->db->row('SELECT revision FROM service_visit_terms WHERE company_id=? AND agreement_id=? FOR UPDATE', [$company,$agreement['id']]);
            if ((int)($prior['revision'] ?? 0) !== $data['revision']) {
                throw new BusinessError('服务权益已更新，请读取最新版本。', 409);
            }
            $quota = Input::integer($data['free_visits'], '合同免费次数', 0, 10000);
            if ($quota < $this->used($company, $agreement['id'])) {
                throw new BusinessError('免费次数低于已占用和已结算的次数。', 409);
            }
            $region = Input::text($data['region'], '覆盖地区', 96);
            $price = Money::minor($data['labor_fee'], '标准一小时工费', $signed['currency']);
            $subscription=$data['subscription_id']??null;
            if ($subscription!==null && !$this->db->row('SELECT s.id FROM subscriptions s JOIN agreement_versions v ON v.company_id=s.company_id AND v.agreement_id=s.agreement_id AND v.revision=s.agreement_revision
                WHERE s.company_id=? AND s.id=? AND s.agreement_id=? AND v.currency=?',
                [$company,$subscription,$agreement['id'],$signed['currency']])) {
                throw new BusinessError('选择的订阅账单与服务合同或币种不符。',409);
            }
            $revision = $data['revision'] + 1;
            $this->db->run('INSERT INTO service_visit_terms(company_id,agreement_id,revision,starts_on,ends_on,region,free_visits,labor_minor,currency,subscription_id)
                VALUES(?,?,?,?,?,?,?,?,?,?) AS incoming ON DUPLICATE KEY UPDATE revision=incoming.revision,starts_on=incoming.starts_on,
                ends_on=incoming.ends_on,region=incoming.region,free_visits=incoming.free_visits,labor_minor=incoming.labor_minor,currency=incoming.currency,subscription_id=incoming.subscription_id',
                [$company,$agreement['id'],$revision,$start,$end,$region,$quota,$price,$signed['currency'],$subscription]);
            (new Audit($this->db))->record($actor,$company,'agreement',$agreement['id'],$revision,'service.terms',['free_visits'=>$quota,'region'=>$region]);
            return ['agreement_id'=>$agreement['id'],'revision'=>$revision,'free_visits'=>$quota,'currency'=>$signed['currency'],'labor_minor'=>$price];
        });
    }

    public function register(Access $actor, int $company, array $data): array
    {
        $actor->allow($company,'manager','sales');
        return $this->db->transaction(function () use ($actor,$company,$data): array {
            $agreement=$this->managedContract($actor,$company,$data['agreement_id']);
            if (!$this->db->row('SELECT revision FROM service_visit_terms WHERE company_id=? AND agreement_id=?',[$company,$agreement['id']])) {
                throw new BusinessError('请先设置该合同的服务权益。',409);
            }
            $serial=Input::text($data['serial_no'],'资产序列号',96);
            $id=$this->db->insert('INSERT INTO service_assets(company_id,agreement_id,serial_no,region,skill,active_until) VALUES(?,?,?,?,?,?)',
                [$company,$agreement['id'],$serial,Input::text($data['region'],'资产所在地',96),Input::text($data['skill'],'维修技能',64),Input::date($data['active_until'])]);
            return ['id'=>$id,'serial_no'=>$serial,'agreement_id'=>$agreement['id']];
        });
    }

    public function contact(Access $actor, int $company, array $data): array
    {
        $actor->allow($company,'manager');
        $actor->eligible($company,$data['user_id'],'subscriber');
        return $this->db->transaction(function () use ($actor,$company,$data): array {
            if (!$this->db->row('SELECT id FROM contacts WHERE company_id=? AND id=? FOR SHARE',[$company,$data['contact_id']])) {
                throw new BusinessError('未找到当前公司的联系人。',404);
            }
            $prior=$this->db->row('SELECT contact_id FROM service_portal_contacts WHERE company_id=? AND user_id=? FOR UPDATE',[$company,$data['user_id']]);
            if ($prior && (int)$prior['contact_id']!==$data['contact_id']) {
                throw new BusinessError('该登录账号已绑定其他联系人。',409);
            }
            if ($prior) {
                $this->db->run('UPDATE service_portal_contacts SET org_admin=? WHERE company_id=? AND user_id=?',[(int)$data['org_admin'],$company,$data['user_id']]);
            } else {
                if ($this->db->row('SELECT user_id FROM service_portal_contacts WHERE company_id=? AND contact_id=?',[$company,$data['contact_id']])) {
                    throw new BusinessError('联系人已有门户账号。',409);
                }
                $this->db->run('INSERT INTO service_portal_contacts(company_id,user_id,contact_id,org_admin) VALUES(?,?,?,?)',[$company,$data['user_id'],$data['contact_id'],(int)$data['org_admin']]);
            }
            (new Audit($this->db))->record($actor,$company,'contact',$data['contact_id'],1,'portal.bind',['user_id'=>$data['user_id'],'org_admin'=>$data['org_admin']]);
            return ['user_id'=>$data['user_id'],'contact_id'=>$data['contact_id'],'org_admin'=>$data['org_admin']];
        });
    }

    public function grant(Access $actor, int $company, array $data): array
    {
        $actor->allow($company,'manager','subscriber');
        return $this->db->transaction(function () use ($actor,$company,$data): array {
            $asset=$this->db->row('SELECT a.id,g.account_id FROM service_assets a JOIN agreements g ON g.company_id=a.company_id AND g.id=a.agreement_id
                WHERE a.company_id=? AND a.id=? FOR UPDATE',[$company,$data['asset_id']]);
            if (!$asset) {throw new BusinessError('未找到资产。',404);}
            if (!$actor->has($company,'manager')) {
                $admin=$this->portalContact($company,$actor->userId);
                if (!$admin['org_admin'] || $admin['account_id']!=$asset['account_id']) {throw new BusinessError('无权委托该资产。',403);}
            }
            $contact=$this->portalContact($company,$data['user_id']);
            if ($contact['account_id']!=$asset['account_id']) {throw new BusinessError('联系人与设备不属于同一客户。',404);}
            if ($data['allowed']) {
                $this->db->run('INSERT INTO service_asset_grants(company_id,asset_id,user_id,granted_by) VALUES(?,?,?,?) AS incoming
                    ON DUPLICATE KEY UPDATE granted_by=incoming.granted_by',[$company,$asset['id'],$data['user_id'],$actor->userId]);
            } else {
                $this->db->run('DELETE FROM service_asset_grants WHERE company_id=? AND asset_id=? AND user_id=?',[$company,$asset['id'],$data['user_id']]);
            }
            (new Audit($this->db))->record($actor,$company,'asset',$asset['id'],1,'portal.grant',['user_id'=>$data['user_id'],'allowed'=>$data['allowed']]);
            return ['asset_id'=>$asset['id'],'user_id'=>$data['user_id'],'allowed'=>$data['allowed']];
        });
    }

    private function portalContact(int $company, int $user): array
    {
        return $this->db->row('SELECT p.contact_id,p.org_admin,c.account_id FROM service_portal_contacts p JOIN contacts c ON c.company_id=p.company_id AND c.id=p.contact_id
            WHERE p.company_id=? AND p.user_id=? FOR SHARE',[$company,$user]) ?? throw new BusinessError('未找到门户联系人。',404);
    }

    private function managedContract(Access $actor, int $company, int $id): array
    {
        $agreement=(new Agreements($this->db))->subject($company,$id,true);
        if (!$actor->has($company,'manager') && $agreement['owner_id']!=$actor->userId) {throw new BusinessError('未找到负责的合同。',404);}
        return $agreement;
    }

    private function used(int $company, int $agreement): int
    {
        return (int)$this->db->row("SELECT COUNT(*) AS n FROM asset_service_cases WHERE company_id=? AND agreement_id=? AND entitlement_state IN ('reserved','consumed')",[$company,$agreement])['n'];
    }

    private const PORTAL_ASSETS=' FROM service_assets a JOIN agreements g ON g.company_id=a.company_id AND g.id=a.agreement_id
        JOIN service_portal_contacts p ON p.company_id=a.company_id AND p.user_id=?
        JOIN contacts c ON c.company_id=p.company_id AND c.id=p.contact_id AND c.account_id=g.account_id
        LEFT JOIN service_asset_grants d ON d.company_id=a.company_id AND d.asset_id=a.id AND d.user_id=p.user_id
        WHERE a.company_id=? AND (p.org_admin=1 OR d.user_id IS NOT NULL)';

    public function visible(Access $actor, int $company): array
    {
        $actor->allow($company,'subscriber');
        return $this->db->rows('SELECT a.*,g.reference_no'.self::PORTAL_ASSETS.' ORDER BY a.serial_no,a.id',[$actor->userId,$company]);
    }

    public function portalAsset(Access $actor, int $company, int $asset, bool $lock=false): array
    {
        $actor->allow($company,'subscriber');
        return $this->db->row('SELECT a.*,p.contact_id'.self::PORTAL_ASSETS.' AND a.id=?'.($lock?' FOR UPDATE':''),[$actor->userId,$company,$asset])
            ?? throw new BusinessError('未找到已授权资产。',404);
    }

    /** The enclosing intake transaction already owns the contract lock. */
    public function reserve(int $company, array $asset, array $signed, int $ticket, string $received, bool $contractActive): array
    {
        $terms=$this->db->row('SELECT * FROM service_visit_terms WHERE company_id=? AND agreement_id=? FOR UPDATE',[$company,$asset['agreement_id']]);
        $date=substr($received,0,10);
        $remaining=max(0,$terms['free_visits']-$this->used($company,$asset['agreement_id']));
        $reason=match(true) {
            !$contractActive || $date<$signed['starts_on'] || $date>$signed['ends_on'] => 'contract_inactive',
            $date>$asset['active_until'] => 'asset_expired',
            $date<$terms['starts_on'] || $date>$terms['ends_on'] => 'outside_term',
            $terms['region']!==$asset['region'] => 'outside_region',
            $remaining===0 => 'quota_exhausted',
            default => 'covered',
        };
        $covered=$reason==='covered';
        $snapshot=['agreement_id'=>$asset['agreement_id'],'agreement_revision'=>$signed['revision'],'terms_revision'=>$terms['revision'],
            'serial_no'=>$asset['serial_no'],'region'=>$asset['region'],'coverage_region'=>$terms['region'],'active_until'=>$asset['active_until'],
            'starts_on'=>$terms['starts_on'],'ends_on'=>$terms['ends_on'],'free_visits'=>(int)$terms['free_visits'],'remaining_after'=>$remaining-(int)$covered,
            'currency'=>$terms['currency'],'subscription_id'=>$terms['subscription_id'],'labor_minor'=>(int)$terms['labor_minor'],'estimated_payable_minor'=>$covered?0:(int)$terms['labor_minor'],'reason'=>$reason];
        $this->db->run('INSERT INTO asset_service_cases(company_id,ticket_id,asset_id,agreement_id,contact_id,covers_labor,entitlement_state,snapshot)
            VALUES(?,?,?,?,?,?,?,?)',[$company,$ticket,$asset['id'],$asset['agreement_id'],$asset['contact_id'],(int)$covered,$covered?'reserved':'uncovered',Input::json($snapshot)]);
        return $snapshot;
    }
}
