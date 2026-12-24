import { router } from '@inertiajs/react';
import { useState } from 'react';
import AgreementController from '@/actions/App/Http/Controllers/Rentals/AgreementController';
import { Button } from '@/components/ui/button';
import type { AgreementChange } from '@/types/rentals';

/**
 * A rental that changed after the customer signed: what's different, and
 * the choice between a new signature and keeping the one on file.
 */
export function AgreementChanged({
    rentalId,
    changes,
}: {
    rentalId: number;
    changes: AgreementChange[];
}) {
    const [saving, setSaving] = useState(false);

    if (changes.length === 0) {
        return null;
    }

    function choose(choice: 'sign_again' | 'keep') {
        router.post(
            AgreementController.changed.url(rentalId),
            { choice },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <section
            aria-label="Changed since it was signed"
            className="grid gap-3 rounded-[10px] border border-warning/30 bg-warning-soft p-4 text-sm"
        >
            <p className="font-semibold text-warning">
                This rental changed after the customer signed
            </p>
            <dl className="grid gap-1.5">
                {changes.map((c) => (
                    <div key={c.label}>
                        <dt className="font-medium">{c.label}</dt>
                        <dd className="break-words">
                            <s className="text-subtle">{c.signed}</s>{' '}
                            <span className="sr-only">is now</span> {c.now}
                        </dd>
                    </div>
                ))}
            </dl>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    size="sm"
                    disabled={saving}
                    onClick={() => choose('sign_again')}
                >
                    Ask them to sign again
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={saving}
                    onClick={() => choose('keep')}
                >
                    Keep the signature
                </Button>
            </div>
        </section>
    );
}
