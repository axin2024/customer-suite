<?php

declare(strict_types=1);

namespace CustomerSuite;

final class FieldWorkbench
{
    public function __construct(private readonly Database $db)
    {
    }

    public function page(Access $actor,int $company,array $query):array
    {
        $manager=$actor->has($company,'manager');
        $assets=$actor->has($company,'subscriber')?(new ServiceAssets($this->db))->visible($actor,$company):[];
        $params=[$company];
        $scope=[];
        if ($manager) {$scope[]='1=1';}
        if ($assets) {
            $scope[]='c.asset_id IN ('.implode(',',array_fill(0,count($assets),'?')).')';
            array_push($params,...array_column($assets,'id'));
        }
        foreach (['delivery'=>'SELECT 1 FROM field_visits v WHERE v.company_id=c.company_id AND v.ticket_id=c.ticket_id AND v.engineer_id=?',
                'service'=>'SELECT 1 FROM service_contract_grants g WHERE g.company_id=c.company_id AND g.agreement_id=c.agreement_id AND g.user_id=?',
                'success'=>'SELECT 1 FROM success_assignments s WHERE s.company_id=c.company_id AND s.agreement_id=c.agreement_id AND s.owner_id=?'] as $role=>$predicate) {
            if (!$manager && $actor->has($company,$role)) {$scope[]='EXISTS('.$predicate.')';$params[]=$actor->userId;}
        }
        $where=$scope?'('.implode(' OR ',$scope).')':'1=0';
        if (isset($query['before'])) {$where.=' AND c.ticket_id<?';$params[]=Input::id($query['before']);}
        $tickets=$this->db->rows('SELECT c.ticket_id,c.stage,a.serial_no,t.title FROM asset_service_cases c JOIN service_assets a
            ON a.company_id=c.company_id AND a.id=c.asset_id JOIN service_tickets t ON t.company_id=c.company_id AND t.id=c.ticket_id
            WHERE c.company_id=? AND '.$where.' ORDER BY c.ticket_id DESC LIMIT 41',$params);
        $more=count($tickets)>40;
        if ($more) {array_pop($tickets);}
        $record=isset($query['id'])?(new RepairPortal($this->db))->record($actor,$company,Input::id($query['id'])):null;
        $canSchedule=$record && ($manager || ($actor->has($company,'service') && (new ServiceSettings($this->db))->canWork($company,$record['agreement_id'],$actor->userId)));
        $shifts=$canSchedule?$this->db->rows('SELECT f.engineer_id,u.display_name,f.start_at,f.end_at FROM field_shifts f JOIN users u ON u.id=f.engineer_id AND u.active=1
            WHERE f.company_id=? AND f.skill=? AND f.region=? AND f.end_at>UTC_TIMESTAMP() ORDER BY f.start_at,f.id LIMIT 100',[$company,$record['skill'],$record['region']]):[];
        $review=isset($query['agreement'])?(new FieldReview($this->db))->report($actor,$company,Input::id($query['agreement']),Input::integer($query['days']??7,'观察天数',1,90)):null;
        $contact=$actor->has($company,'subscriber')?$this->db->row('SELECT org_admin FROM service_portal_contacts WHERE company_id=? AND user_id=?',[$company,$actor->userId]):null;
        return compact('manager','assets','tickets','more','record','shifts','canSchedule','review','contact');
    }
}
