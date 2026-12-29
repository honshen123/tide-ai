<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\IdGenerator;
use think\facade\Db;

class EnterpriseLeadService
{
    public function submitLead(array $input, string $ip): array
    {
        $contactName = trim((string)($input['contact_name'] ?? ''));
        $companyName = trim((string)($input['company_name'] ?? ''));
        $contactInfo = trim((string)($input['contact_info'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $monthlyVolume = trim((string)($input['monthly_volume'] ?? ''));
        $requirements = trim((string)($input['requirements'] ?? ''));

        if ($contactName === '' || mb_strlen($contactName) > 64) {
            throw new BizException('请填写联系人姓名（不超过 64 字）', 42275, 422);
        }
        if ($companyName === '' || mb_strlen($companyName) > 160) {
            throw new BizException('请填写企业或店铺名称', 42276, 422);
        }
        if ($contactInfo === '' || mb_strlen($contactInfo) < 5 || mb_strlen($contactInfo) > 128) {
            throw new BizException('请填写有效的手机号或微信号，方便顾问联系', 42277, 422);
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('企业邮箱格式不正确', 42278, 422);
        }

        $now = date('Y-m-d H:i:s');
        $leadNo = IdGenerator::generate('LEAD');
        $id = (int)Db::name('enterprise_lead')->insertGetId([
            'lead_no'        => $leadNo,
            'contact_name'   => $contactName,
            'company_name'   => $companyName,
            'contact_info'   => $contactInfo,
            'email'          => $email,
            'monthly_volume' => mb_substr($monthlyVolume, 0, 64),
            'requirements'   => mb_substr($requirements, 0, 500),
            'status'         => 'new',
            'ip'             => mb_substr($ip, 0, 64),
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        // 通知平台超级管理员有新企业定制咨询线索
        $admins = Db::name('sys_user')->where('is_super_admin', 1)->where('status', 1)->select()->toArray();
        foreach ($admins as $adm) {
            Db::name('system_notice')->insert([
                'tenant_id'   => (int)$adm['tenant_id'],
                'user_id'     => (int)$adm['id'],
                'title'       => "新企业咨询线索：{$companyName}",
                'content'     => "联系人 {$contactName}（{$contactInfo}）提交了企业演示/定制报价咨询，规模：{$monthlyVolume}。",
                'notice_type' => 'system',
                'is_read'     => 0,
                'created_at'  => $now,
            ]);
        }

        return Db::name('enterprise_lead')->where('id', $id)->find();
    }

    public function adminList(?string $status = null): array
    {
        $q = Db::name('enterprise_lead')->order('id', 'desc')->limit(200);
        if ($status && in_array($status, ['new', 'contacted', 'converted', 'closed'], true)) {
            $q->where('status', $status);
        }
        return $q->select()->toArray();
    }

    public function adminUpdate(int $adminUserId, int $id, array $input): array
    {
        $row = Db::name('enterprise_lead')->where('id', $id)->find();
        if (!$row) {
            throw new BizException('咨询线索不存在', 40475, 404);
        }
        $status = trim((string)($input['status'] ?? $row['status']));
        if (!in_array($status, ['new', 'contacted', 'converted', 'closed'], true)) {
            throw new BizException('无效的线索状态', 42279, 422);
        }
        $note = mb_substr(trim((string)($input['follow_up_note'] ?? $row['follow_up_note'])), 0, 255);
        $now = date('Y-m-d H:i:s');
        Db::name('enterprise_lead')->where('id', $id)->update([
            'status'         => $status,
            'follow_up_note' => $note,
            'updated_at'     => $now,
        ]);
        Db::name('sys_operation_log')->insert([
            'tenant_id'       => 1,
            'user_id'         => $adminUserId,
            'module'          => 'admin_lead',
            'action'          => 'update_lead_' . $status,
            'http_method'     => 'PUT',
            'path'            => "/api/v1/admin/leads/{$id}",
            'ip'              => '127.0.0.1',
            'request_summary' => json_encode(['lead_no' => $row['lead_no'], 'status' => $status], JSON_UNESCAPED_UNICODE),
            'response_code'   => 200,
            'duration_ms'     => 0,
            'created_at'      => $now,
        ]);
        return Db::name('enterprise_lead')->where('id', $id)->find();
    }

    public function funnelSummary(): array
    {
        $rows = Db::name('enterprise_lead')
            ->field('status, COUNT(*) AS cnt')
            ->group('status')
            ->select()
            ->toArray();
        $map = ['new' => 0, 'contacted' => 0, 'converted' => 0, 'closed' => 0];
        $total = 0;
        foreach ($rows as $r) {
            $st = (string)($r['status'] ?? '');
            $c = (int)($r['cnt'] ?? 0);
            $total += $c;
            if (isset($map[$st])) {
                $map[$st] = $c;
            }
        }
        $conversionRate = $total > 0 ? round(($map['converted'] / $total) * 100, 1) : 0.0;
        return [
            'total'           => $total,
            'new'             => $map['new'],
            'contacted'       => $map['contacted'],
            'converted'       => $map['converted'],
            'closed'          => $map['closed'],
            'conversion_rate' => $conversionRate,
        ];
    }
}
