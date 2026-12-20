<?php

namespace App\Models;

use App\Enums\LogoAnimation;
use App\Enums\LogoRenderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One video of a logo, made by the worker outside this server's web process.
 */
#[Fillable(['logo_order_id', 'animation', 'is_final', 'background', 'status', 'attempts', 'taken_at', 'finished_at', 'told_at', 'video_path', 'message'])]
class LogoRender extends Model
{
    /**
     * Without the watermark only when the order is paid, whatever was asked for.
     */
    public function withoutWatermark(): bool
    {
        return $this->is_final && $this->order->paid_at !== null;
    }

    /**
     * @return BelongsTo<LogoOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(LogoOrder::class, 'logo_order_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'animation' => LogoAnimation::class,
            'status' => LogoRenderStatus::class,
            'is_final' => 'boolean',
            'attempts' => 'integer',
            'taken_at' => 'datetime',
            'finished_at' => 'datetime',
            'told_at' => 'datetime',
        ];
    }
}
