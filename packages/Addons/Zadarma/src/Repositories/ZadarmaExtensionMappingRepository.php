<?php

namespace Addons\Zadarma\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Core\Eloquent\Repository;

class ZadarmaExtensionMappingRepository extends Repository
{
    /**
     * Specify Model class name
     *
     * @return mixed
     */
    public function model()
    {
        return 'Addons\Zadarma\Contracts\ZadarmaExtensionMapping';
    }

    /**
     * All mappings keyed by user id, for prefilling the settings form.
     */
    public function getAllKeyedByUserId()
    {
        return $this->model->newQuery()->get()->keyBy('user_id');
    }

    /**
     * Resolve the Krayin user id mapped to a SIP extension, if any.
     */
    public function findUserIdByExtension(?string $extension): ?int
    {
        if (empty($extension)) {
            return null;
        }

        /**
         * Zadarma's webhook reports the short PBX number ("100") in
         * `internal`, while the settings form is naturally filled with the
         * full SIP login ("507778-100"). Matching only the exact string
         * meant every call fell through to the default owner, so the part
         * after the last dash is compared as well.
         */
        $short = Str::afterLast($extension, '-');

        return $this->model->newQuery()
            ->where('extension', $extension)
            ->orWhere('extension', $short)
            ->orWhere('extension', 'like', '%-'.addcslashes($short, '%_\\'))
            ->orderByRaw('extension = ? desc', [$extension])
            ->value('user_id');
    }

    /**
     * Resolve the SIP extension mapped to a Krayin user id, if any.
     */
    public function findExtensionByUserId(int $userId): ?string
    {
        return $this->model->newQuery()
            ->where('user_id', $userId)
            ->value('extension');
    }

    /**
     * Replace the extension mappings with the given `user_id => extension`
     * pairs. Users left out, or given a blank extension, have their mapping
     * removed.
     */
    public function saveMappings(array $extensionsByUserId): void
    {
        DB::transaction(function () use ($extensionsByUserId) {
            $desired = [];

            foreach ($extensionsByUserId as $userId => $extension) {
                $extension = trim((string) $extension);

                if ($extension !== '') {
                    $desired[$userId] = $extension;
                }
            }

            /**
             * Cleared in full before anything is written. `extension` is
             * unique, so moving one agent's number to another in the same
             * save collided as soon as the new owner was written before the
             * old one was released — and which came first was decided by
             * nothing more than the order of the form's array keys. Handing
             * over an extension when somebody leaves is routine, and it used
             * to surface as a 500.
             */
            $this->model->newQuery()
                ->whereIn('user_id', array_keys($extensionsByUserId))
                ->orWhereIn('extension', array_values($desired))
                ->delete();

            foreach ($desired as $userId => $extension) {
                $this->model->newQuery()->create([
                    'user_id'   => $userId,
                    'extension' => $extension,
                ]);
            }
        });
    }
}
