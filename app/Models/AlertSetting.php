<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Admin → Alerts (#6545). One row at most. Only AlertController writes it, so nothing is mass assigned.
 *
 * @property int $id
 * @property string $webhook_url encrypted with APP_KEY
 * @property int|null $updated_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AlertSetting extends Model
{
    /**
     * Never in toArray()/JSON, so no page, log or API answer can carry it.
     *
     * @var list<string>
     */
    protected $hidden = ['webhook_url'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'webhook_url' => 'encrypted',
        ];
    }
}
