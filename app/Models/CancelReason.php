<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A cancellation reason (SRS §2.5). Never deleted: deactivating hides it
 * from the picker and keeps it on old orders.
 *
 * @property int $id
 * @property string $text
 * @property bool $is_active
 */
#[Fillable(['text', 'is_active'])]
class CancelReason extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
