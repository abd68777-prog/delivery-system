<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Enums\PrintType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Record an invoice print or PDF download (both roles).
 */
class RecordPrintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::InvoicesPrint->value) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(PrintType::class)],
        ];
    }

    public function printType(): PrintType
    {
        return PrintType::from((string) $this->validated('type'));
    }
}
