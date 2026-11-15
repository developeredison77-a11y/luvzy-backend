<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use Illuminate\Http\Request;

final class AdminAuditService
{
    public function record(
        Request $request,
        string $action,
        string $result,
        ?AdminUser $actor = null,
        ?string $subjectType = null,
        int|string|null $subjectId = null,
        ?string $reason = null,
        ?array $before = null,
        ?array $after = null,
    ): AdminAuditLog {
        return AdminAuditLog::query()->create([
            'admin_user_id' => $actor?->getKey(),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId === null ? null : (string) $subjectId,
            'result' => $result,
            'reason' => $reason,
            'before_values' => $this->redact($before),
            'after_values' => $this->redact($after),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'request_id' => mb_substr((string) $request->header('X-Request-Id'), 0, 100) ?: null,
        ]);
    }

    private function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach (array_keys($values) as $key) {
            if (preg_match('/password|token|secret|credential|bank|account_number|message|body/i', (string) $key)) {
                unset($values[$key]);
            }
        }

        return $values;
    }
}
