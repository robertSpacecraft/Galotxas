<?php

namespace App\Http\Resources\Concerns;

trait ResolvesOfficialSnapshotPublicName
{
    /**
     * G0.5b-FIX H01: only the name filtered by OfficialResultPublicIdentityPolicy
     * is published. A row that did not go through the policy fails closed.
     */
    private function officialSnapshotPublicName(?string $effectivePublicDisplayName): string
    {
        $name = (string) $effectivePublicDisplayName;

        return trim($name) === '' ? 'Participante' : $name;
    }
}
