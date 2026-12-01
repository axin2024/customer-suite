<?php

declare(strict_types=1);

namespace CustomerSuite;

final class RepairPortal
{
    public function __construct(private readonly Database $db)
    {
    }

    public function readable(Access $actor, int $company, int $ticket, bool $lock=false): array
    {
        $actor->company($company);
        $row=$this->db->row('SELECT c.*,s.title,s.description,s.state AS ticket_state,s.version,s.received_at,s.escalation_level,s.queue_id,
            s.responded_at,s.resolved_at,s.owner_id,a.serial_no,a.region,a.skill,g.reference_no
            FROM asset_service_cases c JOIN service_tickets s ON s.company_id=c.company_id AND s.id=c.ticket_id
            JOIN service_assets a ON a.company_id=c.company_id AND a.id=c.asset_id
            JOIN agreements g ON g.company_id=c.company_id AND g.id=c.agreement_id
            WHERE c.company_id=? AND c.ticket_id=?'.($lock?' FOR UPDATE':''),[$company,$ticket]);
        if (!$row) {throw new BusinessError('未找到有权查看的报修单。',404);}
        $assigned=$actor->has($company,'delivery') && $this->db->row('SELECT id FROM field_visits WHERE company_id=? AND ticket_id=? AND engineer_id=? LIMIT 1',
            [$company,$ticket,$actor->userId]);
        $success=$actor->has($company,'success') && (new SuccessContracts($this->db))->owner($company,$row['agreement_id'])===$actor->userId;
        if (!$actor->has($company,'manager') && !$assigned && !$success && !($actor->has($company,'service') && (new ServiceSettings($this->db))->canWork($company,$row['agreement_id'],$actor->userId,$lock))) {
            (new ServiceAssets($this->db))->portalAsset($actor,$company,$row['asset_id'],$lock);
        }
        $row['entitlement']=json_decode($row['snapshot'],true,32,JSON_THROW_ON_ERROR);
        unset($row['snapshot']);
        return $row;
    }

    public function record(Access $actor, int $company, int $ticket): array
    {
        return $this->db->transaction(function () use ($actor,$company,$ticket): array {
            $row=$this->readable($actor,$company,$ticket,true);
            $row['messages']=$this->db->rows('SELECT m.id,m.body,m.file_name,m.media_type,m.sha256,OCTET_LENGTH(m.file_bytes) AS bytes,m.created_at,u.display_name AS author
                FROM repair_messages m JOIN users u ON u.id=m.author_id WHERE m.company_id=? AND m.ticket_id=? ORDER BY m.id',[$company,$ticket]);
            $row['clocks']=$this->db->rows('SELECT kind,deadline_at,stopped_at FROM sla_clocks WHERE company_id=? AND ticket_id=? ORDER BY kind',[$company,$ticket]);
            $row['visits']=$this->db->rows('SELECT v.*,u.display_name AS engineer FROM field_visits v JOIN users u ON u.id=v.engineer_id WHERE v.company_id=? AND v.ticket_id=? ORDER BY visit_no',[$company,$ticket]);
            $row['charges']=$this->db->rows('SELECT id,kind,original_id,currency,gross_minor,discount_minor,amount_minor,issued_at FROM field_charges WHERE company_id=? AND ticket_id=? ORDER BY id',[$company,$ticket]);
            return $row;
        });
    }

    public function message(Access $actor, int $company, array $data): array
    {
        return $this->db->transaction(function () use ($actor,$company,$data): array {
            $row=$this->readable($actor,$company,$data['ticket_id'],true);
            if (!$actor->has($company,'manager') && !($actor->has($company,'service') && (new ServiceSettings($this->db))->canWork($company,$row['agreement_id'],$actor->userId,true))
                && !($actor->has($company,'delivery') && $this->db->row('SELECT id FROM field_visits WHERE company_id=? AND ticket_id=? AND engineer_id=?',[$company,$data['ticket_id'],$actor->userId]))) {
                (new ServiceAssets($this->db))->portalAsset($actor,$company,$row['asset_id'],true);
            }
            if (in_array($row['stage'],['accepted','void'],true)) {throw new BusinessError('当前报修单已结束。',409);}
            $text=Input::text($data['body'],'补件说明',3000);
            $file=$this->image($data);
            $id=$this->db->insert('INSERT INTO repair_messages(company_id,ticket_id,author_id,body,file_name,media_type,sha256,file_bytes) VALUES(?,?,?,?,?,?,?,?)',
                [$company,$row['ticket_id'],$actor->userId,$text,$file['name']??null,$file['media']??null,$file['hash']??null,$file['bytes']??null]);
            return ['id'=>$id,'ticket_id'=>$row['ticket_id'],'sha256'=>$file['hash']??null];
        });
    }

    private function image(array $data): ?array
    {
        if (!isset($data['file_base64'],$data['file_name'])) {
            if (isset($data['file_base64']) || isset($data['file_name'])) {throw new BusinessError('图片文件名和内容需要同时提交。');}
            return null;
        }
        $name=Input::text($data['file_name'],'图片文件名',180);
        $bytes=base64_decode($data['file_base64'],true);
        if ($bytes===false || strlen($bytes)>2*1024*1024 || strpbrk($name,"/\\\r\n")!==false || base64_encode($bytes)!==$data['file_base64']) {
            throw new BusinessError('请选择 2 MiB 以内的 PNG 或 JPEG 图片。',415);
        }
        $info=@getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true) || min($info[0],$info[1])<1 || max($info[0],$info[1])>16384) {
            throw new BusinessError('图片数据不是有效的 PNG 或 JPEG。',415);
        }
        return ['name'=>$name,'media'=>$info['mime'],'hash'=>hash('sha256',$bytes),'bytes'=>$bytes];
    }

    public function attachment(Access $actor, int $company, int $ticket, int $id): array
    {
        return $this->db->transaction(function () use ($actor,$company,$ticket,$id): array {
            $this->readable($actor,$company,$ticket,true);
            return $this->db->row('SELECT file_name,media_type,sha256,file_bytes FROM repair_messages WHERE company_id=? AND ticket_id=? AND id=? AND file_bytes IS NOT NULL',[$company,$ticket,$id])
                ?? throw new BusinessError('未找到该报修单的附件。',404);
        });
    }
}
