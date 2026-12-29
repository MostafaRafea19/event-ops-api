<?php

declare(strict_types=1);

namespace App\Modules\Integration\Models;

use App\Modules\Integration\Enums\OutboxStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $message_id
 * @property int $tenant_id
 * @property string $aggregate_type
 * @property int $aggregate_id
 * @property string $event_type
 * @property int $schema_version
 * @property string $routing_key
 * @property array<string, mixed> $payload
 * @property OutboxStatus $status
 * @property int $attempts
 * @property string|null $leased_by
 * @property Carbon|null $leased_until
 * @property string|null $last_error
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class OutboxMessage extends Model
{
    protected $table = 'outbox_messages';

    /** @var list<string> */
    protected $fillable = [
        'message_id',
        'tenant_id',
        'aggregate_type',
        'aggregate_id',
        'event_type',
        'schema_version',
        'routing_key',
        'payload',
        'status',
        'attempts',
        'leased_by',
        'leased_until',
        'last_error',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'aggregate_id' => 'integer',
            'schema_version' => 'integer',
            'payload' => 'array',
            'status' => OutboxStatus::class,
            'attempts' => 'integer',
            'leased_until' => 'datetime',
            'published_at' => 'datetime',
        ];
    }
}
