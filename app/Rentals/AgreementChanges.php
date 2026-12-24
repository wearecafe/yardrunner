<?php

namespace App\Rentals;

use App\Audit\Audit;
use App\Models\Rental;
use App\Models\RentalAgreement;
use Illuminate\Support\Facades\DB;

/**
 * A rental that changed after it was signed. Whether the signature still
 * covers it is the business's call, so staff are shown what's different and
 * choose: ask for a new signature, or keep the one they have. Nothing is
 * blocked until they do.
 */
class AgreementChanges
{
    /** Summary fields a customer agreed to, as staff read them. */
    private const FIELDS = [
        'equipment' => 'Equipment',
        'out' => 'Out',
        'due_back' => 'Due back',
        'total' => 'Total',
        'deposit' => 'Deposit',
        'damage_waiver' => 'Damage waiver',
    ];

    public function __construct(private readonly PrepareAgreement $prepare) {}

    /**
     * What's different from what was signed (or last kept), while the
     * rental can still change.
     *
     * @return list<array{label: string, signed: string, now: string}>
     */
    public function for(Rental $rental): array
    {
        $agreement = $rental->agreement;

        if ($agreement?->signed_at === null || ! $rental->isEditable()) {
            return [];
        }

        $agreed = $agreement->kept_summary ?? $agreement->summary;
        $now = $this->prepare->summary($rental);
        $changes = [];

        foreach (self::FIELDS as $field => $label) {
            $was = self::text($agreed[$field] ?? '');
            $is = self::text($now[$field]);

            if ($was !== $is) {
                $changes[] = ['label' => $label, 'signed' => $was, 'now' => $is];
            }
        }

        return $changes;
    }

    /**
     * A fresh agreement to sign. The signed one stays on file.
     */
    public function signAgain(Rental $rental): RentalAgreement
    {
        $this->guard($rental);

        return DB::transaction(function () use ($rental) {
            $signed = $rental->agreement;
            $rental->setRelation('agreement', null);
            $agreement = $this->prepare->handle($rental);

            Audit::record($rental, 'signature asked for again', note: "Changed since {$signed?->signer_name} signed. The first signature is kept on file.");

            return $agreement;
        });
    }

    public function keep(Rental $rental): void
    {
        $this->guard($rental);

        $changed = implode(', ', array_map(fn (array $c) => "{$c['label']}: {$c['signed']} → {$c['now']}", $this->for($rental)));
        $rental->agreement?->forceFill(['kept_summary' => $this->prepare->summary($rental)])->save();

        Audit::record($rental, 'signature kept', note: $changed);
    }

    private function guard(Rental $rental): void
    {
        if ($this->for($rental) === []) {
            RentalRules::fail('Nothing has changed since this rental was signed.', 'agreement');
        }
    }

    private static function text(mixed $value): string
    {
        return is_array($value) ? implode(', ', array_map(strval(...), $value)) : (string) $value;
    }
}
