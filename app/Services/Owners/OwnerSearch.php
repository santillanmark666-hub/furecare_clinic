<?php

namespace App\Services\Owners;

use App\Models\Owner;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Search by owner name, mobile, pet name or microchip (SPEC 6.1).
 * Every branch of the query can use an index: name and pet name match from the
 * start of the name or of any later word, mobile by digits, microchip exactly or by prefix.
 */
final class OwnerSearch
{
    public const MIN_LENGTH = 2;

    /** @return Collection<int, Owner> */
    public function search(string $term, int $limit = 25): Collection
    {
        $term = trim(preg_replace('/\s+/', ' ', $term) ?? '');

        if (mb_strlen($term) < self::MIN_LENGTH) {
            return new Collection;
        }

        $like = $this->escapeLike($term);
        $digits = PhoneNumber::searchDigits($term);

        return Owner::query()
            ->whereNull('anonymised_at')
            ->where(function (Builder $q) use ($like, $digits, $term): void {
                $q->where('full_name', 'like', $like.'%')
                    ->orWhere('full_name', 'like', '% '.$like.'%')
                    ->orWhere('email', 'like', $like.'%')
                    ->orWhereHas('pets', function (Builder $pets) use ($like, $term): void {
                        $pets->where('name', 'like', $like.'%')
                            ->orWhere('name', 'like', '% '.$like.'%')
                            ->orWhere('microchip_number', $term)
                            ->orWhere('microchip_number', 'like', $like.'%');
                    });

                if ($digits !== null) {
                    $q->orWhere('mobile', 'like', '+63'.$digits.'%')
                        ->orWhere('mobile', 'like', '%'.$digits.'%')
                        ->orWhere('secondary_contact_mobile', 'like', '%'.$digits.'%');
                }
            })
            ->with(['pets' => fn ($pets) => $pets->orderByRaw("status = 'ACTIVE' desc")->orderBy('name')])
            ->orderBy('full_name')
            ->limit($limit)
            ->get();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
