<?php

namespace App\Domain\Seo\Actions;

use App\Domain\Seo\Contracts\PublicSeo;
use App\Domain\Seo\Models\SeoRedirect;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Usuwa przekierowanie 301 z wpisem do dziennika audytu. */
class DeleteSeoRedirect
{
    public function __construct(private PublicSeo $publicSeo) {}

    public function handle(User $actor, SeoRedirect $redirect, string $reason): void
    {
        Gate::forUser($actor)->authorize('manage-settings');

        $cleanReason = SaveSeoEntry::cleanText($reason);
        Validator::make(
            ['reason' => $cleanReason],
            ['reason' => ['required', 'string', 'max:255']],
            [],
            ['reason' => 'powód usunięcia'],
        )->validate();

        DB::transaction(function () use ($actor, $redirect, $cleanReason): void {
            $locked = SeoRedirect::query()->lockForUpdate()->findOrFail($redirect->id);

            $old = [
                'source_path' => $locked->source_path,
                'target_path' => $locked->target_path,
                'active' => $locked->active,
                'reason' => $locked->reason,
            ];

            activity('seo_redirects')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('deleted')
                ->withProperties([
                    'old' => $old,
                    'new' => null,
                    'reason' => $cleanReason,
                ])
                ->log('Usunięto przekierowanie 301.');

            $locked->delete();

            DB::afterCommit(fn () => $this->publicSeo->forgetRedirects());
        });
    }
}
