<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Validator;

/** Authorizes and validates the Chat Monitoring list and the conversation detail page (metadata only). */
final class AdminChatIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->hasPermission('conversations.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:active,empty,blocked,blocked_chat,blocked_all'],
            'reported' => ['sometimes', 'nullable', 'boolean'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'sort' => ['sometimes', 'nullable', 'in:latest,oldest,last_message'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:512'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('from') && $this->filled('to') && $this->date('from')?->diffInDays($this->date('to')) > 366) {
                $validator->errors()->add('to', 'The date range cannot exceed 366 days.');
            }
        });
    }

    /**
     * The list cursor, only when it has the exact shape Laravel issues for the (updated_at, id) order. Cursor::fromEncoded
     * throws on a well-formed JSON cursor that lacks its keys, so forged cursors are rejected here and open page one.
     */
    public function paginationCursor(): ?Cursor
    {
        $raw = $this->query('cursor');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) base64_decode(str_replace(['-', '_'], ['+', '/'], $raw), true), true);
        if (! is_array($decoded) || ! is_bool($decoded['_pointsToNextItems'] ?? null)
            || ! array_key_exists('updated_at', $decoded) || ! array_key_exists('id', $decoded)) {
            return null;
        }
        $updatedAt = $decoded['updated_at'];
        $id = $decoded['id'];
        if (! (is_int($id) || (is_string($id) && ctype_digit($id)))
            || ! ($updatedAt === null || (is_string($updatedAt) && strtotime($updatedAt) !== false))) {
            return null;
        }

        return new Cursor(['updated_at' => $updatedAt, 'id' => (int) $id], $decoded['_pointsToNextItems']);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $filters = array_filter($this->safe()->except('cursor'), static fn ($value): bool => $value !== null && $value !== '');
        if (array_key_exists('reported', $filters)) {
            if ($this->boolean('reported')) {
                $filters['reported'] = true;
            } else {
                unset($filters['reported']);
            }
        }

        return $filters;
    }
}
