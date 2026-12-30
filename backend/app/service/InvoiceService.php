<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\IdGenerator;
use think\facade\Db;

class InvoiceService
{
    public function listTenantInvoices(int $tenantId): array
    {
        return Db::name('invoice_request')
            ->where('tenant_id', $tenantId)
            ->order('id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();
    }

    public function createInvoiceRequest(int $tenantId, int $userId, array $input): array
    {
        $orderNo = trim((string)($input['order_no'] ?? ''));
        $invoiceType = trim((string)($input['invoice_type'] ?? 'normal'));
        $title = trim((string)($input['title'] ?? ''));
        $taxId = strtoupper(trim((string)($input['tax_id'] ?? '')));
        $receiverEmail = strtolower(trim((string)($input['receiver_email'] ?? '')));
        $bankName = trim((string)($input['bank_name'] ?? ''));
        $bankAccount = trim((string)($input['bank_account'] ?? ''));
        $companyAddress = trim((string)($input['company_address'] ?? ''));
        $companyPhone = trim((string)($input['company_phone'] ?? ''));

        if ($orderNo === '') {
            throw new BizException('请选择需要开票的订单编号', 42260, 422);
        }
        if (!in_array($invoiceType, ['normal', 'special'], true)) {
            throw new BizException('发票类型仅支持普通发票(normal)或专用发票(special)', 42261, 422);
        }
        if ($title === '' || mb_strlen($title) > 160) {
            throw new BizException('发票抬头不能为空且不超过 160 字', 42262, 422);
        }
        if (!filter_var($receiverEmail, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的收票电子邮箱', 42263, 422);
        }
        if ($invoiceType === 'special') {
            if ($taxId === '' || strlen($taxId) < 15 || strlen($taxId) > 25) {
                throw new BizException('增值税专用发票必须填写 15-25 位纳税人识别号', 42264, 422);
            }
            if ($bankName === '' || $bankAccount === '' || $companyAddress === '' || $companyPhone === '') {
                throw new BizException('增值税专用发票必须填写完整的开户行、账号、企业地址及电话', 42265, 422);
            }
        } elseif ($taxId !== '' && (strlen($taxId) < 15 || strlen($taxId) > 25)) {
            throw new BizException('纳税人识别号格式不正确（需 15-25 位）', 42264, 422);
        }

        // 严格从本租户已支付订单中查找真实金额（禁止信任前端传入金额）
        $orderType = '';
        $amount = 0.0;
        $mOrder = Db::name('membership_order')
            ->where('order_no', $orderNo)
            ->where('tenant_id', $tenantId)
            ->find();
        if ($mOrder) {
            if ($mOrder['status'] !== 'paid') {
                throw new BizException('仅支持对已支付成功的订单申请开票', 42266, 422);
            }
            $orderType = 'membership';
            $amount = (float)$mOrder['amount'];
        } else {
            $rOrder = Db::name('recharge_order')
                ->where('order_no', $orderNo)
                ->where('tenant_id', $tenantId)
                ->find();
            if (!$rOrder) {
                throw new BizException('订单不存在或无权操作该订单', 40460, 404);
            }
            if ($rOrder['status'] !== 'paid') {
                throw new BizException('仅支持对已支付成功的订单申请开票', 42266, 422);
            }
            $orderType = 'recharge';
            $amount = (float)$rOrder['amount'];
        }

        if ($amount <= 0) {
            throw new BizException('0 元订单无需开具发票', 42267, 422);
        }

        return Db::transaction(function () use (
            $tenantId, $userId, $orderNo, $orderType, $amount,
            $invoiceType, $title, $taxId, $receiverEmail,
            $bankName, $bankAccount, $companyAddress, $companyPhone
        ) {
            $existing = Db::name('invoice_request')
                ->where('order_no', $orderNo)
                ->whereIn('status', ['pending', 'issued'])
                ->lock(true)
                ->find();
            if ($existing) {
                throw new BizException('该订单已提交开票申请或已开具发票，请勿重复申请', 40960, 409);
            }

            $now = date('Y-m-d H:i:s');
            $invoiceNo = IdGenerator::generate('INV');
            $id = (int)Db::name('invoice_request')->insertGetId([
                'invoice_no'      => $invoiceNo,
                'tenant_id'       => $tenantId,
                'user_id'         => $userId,
                'order_no'        => $orderNo,
                'order_type'      => $orderType,
                'amount'          => number_format($amount, 2, '.', ''),
                'invoice_type'    => $invoiceType,
                'title'           => $title,
                'tax_id'          => $taxId,
                'receiver_email'  => $receiverEmail,
                'bank_name'       => mb_substr($bankName, 0, 128),
                'bank_account'    => mb_substr($bankAccount, 0, 64),
                'company_address' => mb_substr($companyAddress, 0, 255),
                'company_phone'   => mb_substr($companyPhone, 0, 32),
                'status'          => 'pending',
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            return Db::name('invoice_request')->where('id', $id)->find();
        });
    }

    public function adminListInvoices(?string $status = null): array
    {
        $query = Db::name('invoice_request')->alias('i')
            ->leftJoin('sys_tenant t', 't.id = i.tenant_id')
            ->field('i.*, t.name as tenant_name, t.tenant_code')
            ->order('i.id', 'desc')
            ->limit(100);

        if ($status && in_array($status, ['pending', 'issued', 'rejected'], true)) {
            $query->where('i.status', $status);
        }
        return $query->select()->toArray();
    }

    public function adminReviewInvoice(int $adminUserId, int $invoiceId, array $input): array
    {
        $status = trim((string)($input['status'] ?? ''));
        $invoiceCode = trim((string)($input['invoice_code'] ?? ''));
        $rejectReason = trim((string)($input['reject_reason'] ?? ''));

        if (!in_array($status, ['issued', 'rejected'], true)) {
            throw new BizException('审核状态仅支持 issued（已开票）或 rejected（已驳回）', 42268, 422);
        }
        if ($status === 'issued' && $invoiceCode === '') {
            throw new BizException('标记已开票时必须填写电子发票号码或下载链接', 42269, 422);
        }
        if ($status === 'rejected' && $rejectReason === '') {
            throw new BizException('驳回开票申请时必须填写驳回原因', 42270, 422);
        }

        $updated = Db::transaction(function () use ($adminUserId, $invoiceId, $status, $invoiceCode, $rejectReason) {
            $row = Db::name('invoice_request')->where('id', $invoiceId)->lock(true)->find();
            if (!$row) {
                throw new BizException('开票申请不存在', 40461, 404);
            }
            if ($row['status'] !== 'pending') {
                throw new BizException('该开票申请已处理，不可重复审核', 40961, 409);
            }

            $now = date('Y-m-d H:i:s');
            Db::name('invoice_request')->where('id', $invoiceId)->update([
                'status'        => $status,
                'invoice_code'  => $status === 'issued' ? mb_substr($invoiceCode, 0, 128) : '',
                'reject_reason' => $status === 'rejected' ? mb_substr($rejectReason, 0, 255) : '',
                'reviewed_by'   => $adminUserId,
                'reviewed_at'   => $now,
                'updated_at'    => $now,
            ]);

            Db::name('system_notice')->insert([
                'tenant_id'  => (int)$row['tenant_id'],
                'user_id'    => (int)$row['user_id'],
                'title'      => $status === 'issued' ? '电子发票已开具' : '开票申请被驳回',
                'content'    => $status === 'issued'
                    ? "订单 {$row['order_no']} 的电子发票已开具（发票号/链接：{$invoiceCode}），已同步发送至 {$row['receiver_email']}。"
                    : "订单 {$row['order_no']} 的开票申请未通过：{$rejectReason}。您可修正信息后重新提交。",
                'level'      => $status === 'issued' ? 'success' : 'warning',
                'is_read'    => 0,
                'created_at' => $now,
            ]);

            Db::name('sys_operation_log')->insert([
                'tenant_id'       => (int)$row['tenant_id'],
                'user_id'         => $adminUserId,
                'module'          => 'admin_invoice',
                'action'          => 'review_' . $status,
                'http_method'     => 'PUT',
                'path'            => "/api/v1/admin/invoices/{$invoiceId}",
                'ip'              => '127.0.0.1',
                'request_summary' => json_encode([
                    'invoice_no'   => $row['invoice_no'],
                    'order_no'     => $row['order_no'],
                    'status'       => $status,
                    'invoice_code' => $invoiceCode,
                ], JSON_UNESCAPED_UNICODE),
                'response_code'   => 200,
                'duration_ms'     => 0,
                'created_at'      => $now,
            ]);

            return Db::name('invoice_request')->where('id', $invoiceId)->find();
        });

        // 事务提交后通过 MailService 真实投递电子发票/审核结果邮件（发信失败不回滚已落库的审核结果）
        $mailDelivered = false;
        $mailChannel = 'none';
        $mailError = '';
        $receiverEmail = trim((string)($updated['receiver_email'] ?? ''));
        if ($receiverEmail !== '' && filter_var($receiverEmail, FILTER_VALIDATE_EMAIL)) {
            $subject = $status === 'issued'
                ? "【TIDE 潮汐 AI】电子发票已开具（订单 {$updated['order_no']}）"
                : "【TIDE 潮汐 AI】开票申请审核未通过（订单 {$updated['order_no']}）";
            if ($status === 'issued') {
                $textBody = "您好，您申请的电子发票已开具：\n"
                    . "申请单号：{$updated['invoice_no']}\n"
                    . "关联订单：{$updated['order_no']}\n"
                    . "发票抬头：{$updated['title']}\n"
                    . "开票金额：¥{$updated['amount']}\n"
                    . "发票号/下载链接：{$updated['invoice_code']}\n"
                    . "感谢您使用 TIDE 潮汐 AI。";
                $htmlBody = "<div style=\"font-family:sans-serif;padding:20px;color:#1A1D24;line-height:1.7\">"
                    . "<h3 style=\"margin:0 0 12px;color:#3E5BFF\">电子发票已开具</h3>"
                    . "<p>申请单号：<strong>{$updated['invoice_no']}</strong><br/>"
                    . "关联订单：{$updated['order_no']}<br/>"
                    . "发票抬头：{$updated['title']}<br/>"
                    . "开票金额：<strong>¥{$updated['amount']}</strong><br/>"
                    . "发票号/下载链接：<strong>" . htmlspecialchars((string)$updated['invoice_code'], ENT_QUOTES, 'UTF-8') . "</strong></p>"
                    . "<p style=\"font-size:12px;color:#6D7485\">如有疑问请联系平台客服。</p></div>";
            } else {
                $textBody = "您好，您的电子发票申请（{$updated['invoice_no']}，订单 {$updated['order_no']}）未通过审核。\n"
                    . "驳回原因：{$updated['reject_reason']}\n"
                    . "您可在工作台【套餐与积分】修正抬头或税号信息后重新提交。";
                $htmlBody = "<div style=\"font-family:sans-serif;padding:20px;color:#1A1D24;line-height:1.7\">"
                    . "<h3 style=\"margin:0 0 12px;color:#D97706\">开票申请未通过审核</h3>"
                    . "<p>申请单号：{$updated['invoice_no']}<br/>关联订单：{$updated['order_no']}<br/>"
                    . "驳回原因：<strong>" . htmlspecialchars((string)$updated['reject_reason'], ENT_QUOTES, 'UTF-8') . "</strong></p>"
                    . "<p style=\"font-size:12px;color:#6D7485\">您可在工作台【套餐与积分】修正信息后重新提交申请。</p></div>";
            }

            try {
                $mailRes = (new MailService())->send($receiverEmail, $subject, $textBody, $htmlBody);
                $mailDelivered = (bool)($mailRes['delivered'] ?? false);
                $mailChannel = (string)($mailRes['channel'] ?? 'none');
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
            }
        }

        $updated['mail_delivered'] = $mailDelivered;
        $updated['mail_channel'] = $mailChannel;
        if ($mailError !== '') {
            $updated['mail_error'] = $mailError;
        }
        return $updated;
    }
}
