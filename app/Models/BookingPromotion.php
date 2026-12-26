<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class BookingPromotion extends Model
{
    public const TIMEZONE = 'Africa/Johannesburg';

    protected $casts = [
        'rules' => 'array',
        'enabled' => 'boolean',
        'booking_year' => 'integer',
    ];

    public function activeAt(CarbonImmutable $at): bool
    {
        $local = $at->setTimezone(self::TIMEZONE)->toDateTimeString();

        return $this->enabled && $this->starts_at <= $local && $local < $this->ends_at;
    }

    public function validateRules(): void
    {
        $rules = $this->rules;
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $this->campaign_key)
            || $this->starts_at >= $this->ends_at || !is_array($rules)) {
            throw new InvalidArgumentException('Invalid campaign key, dates or JSON rules.');
        }

        foreach (['room_fees', 'excluded_property_ids', 'residences', 'permanent_rentals'] as $key) {
            if (array_key_exists($key, $rules) && !is_array($rules[$key])) {
                throw new InvalidArgumentException("Invalid {$key} list.");
            }
        }
        if ($this->type === 'percentage') {
            $percent = $rules['discount_percent'] ?? null;
            if (!is_numeric($percent) || $percent <= 0 || $percent > 100 || !empty($rules['publish_fees'])) {
                throw new InvalidArgumentException('A percentage offer needs 0 < discount_percent <= 100 and cannot publish fixed fees.');
            }
        } elseif (in_array($this->type, ['fixed_fee', 'fixed_fee_with_exceptions'], true)) {
            if (!is_int($rules['fee'] ?? null) || $rules['fee'] < 0) {
                throw new InvalidArgumentException('Set fee to a non-negative whole rand amount.');
            }
            if ($this->type === 'fixed_fee_with_exceptions' && empty($rules['room_fees'])) {
                throw new InvalidArgumentException('Room exceptions are missing.');
            }
            foreach ($rules['room_fees'] ?? [] as $id => $fee) {
                if ($this->type !== 'fixed_fee_with_exceptions' || !is_int($id) || $id < 1 || !is_int($fee) || $fee < 0) {
                    throw new InvalidArgumentException('Invalid WordPress room fee exception.');
                }
            }
        } else {
            throw new InvalidArgumentException('Unsupported booking promotion type.');
        }

        if (!empty($rules['publish_fees']) && !empty($rules['excluded_property_ids'])) {
            throw new InvalidArgumentException('Limit WordPress targets using the residence list, not excluded local IDs.');
        }
    }

    public function quote($normalFee, $propertyId, $wpRoomId): ?array
    {
        $this->validateRules();
        $rules = $this->rules;
        if (!is_numeric($normalFee) || (float) $normalFee <= 0 || (int) $propertyId <= 0
            || in_array((int) $propertyId, array_map('intval', $rules['excluded_property_ids'] ?? []), true)) {
            return null;
        }

        if ($this->type === 'percentage') {
            $discount = (float) $rules['discount_percent'];
            $fee = $discount === 100.0 ? 0 : max(1, (int) round($normalFee * (100 - $discount) / 100));
        } else {
            $fee = $rules['room_fees'][(int) $wpRoomId] ?? $rules['fee'];
        }

        return ['fee' => $fee, 'campaign' => $this->campaign_key];
    }
}
