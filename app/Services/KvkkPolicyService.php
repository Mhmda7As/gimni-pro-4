<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientConsent;

class KvkkPolicyService
{
    public function currentVersion(): string
    {
        return (string) config('kvkk.current_version', 'v1.0');
    }

    /**
     * Resolve immutable metadata, canonical text, SHA-256 hash, and public URL for a version.
     *
     * @return array{version: string, title: string, effective_date: string, body_text: string, policy_text_hash: string, policy_url: string}|null
     */
    public function getVersion(string $version): ?array
    {
        $versions = config('kvkk.versions', []);
        if (!isset($versions[$version]) || !is_array($versions[$version])) {
            return null;
        }

        $entry = $versions[$version];
        $canonicalText = $this->normalizePolicyText((string) ($entry['body_text'] ?? ''));

        return [
            'version' => $version,
            'title' => (string) ($entry['title'] ?? "KVKK Policy ({$version})"),
            'effective_date' => (string) ($entry['effective_date'] ?? ''),
            'body_text' => $canonicalText,
            'policy_text_hash' => hash('sha256', $canonicalText),
            'policy_url' => $this->getPolicyUrl($version),
        ];
    }

    public function getPolicyUrl(?string $version = null): string
    {
        $targetVersion = $version ?? $this->currentVersion();

        return route('kvkk.show', ['version' => $targetVersion]);
    }

    public function getPolicyHash(?string $version = null): string
    {
        $targetVersion = $version ?? $this->currentVersion();
        $resolved = $this->getVersion($targetVersion);

        if ($resolved !== null) {
            return $resolved['policy_text_hash'];
        }

        return hash('sha256', $targetVersion);
    }

    /**
     * Normalize line endings and outer whitespace for deterministic cross-environment hashing.
     */
    public function normalizePolicyText(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        return trim($normalized);
    }

    /**
     * Check whether the patient's latest consent record for the exact name & policy version is accepted.
     */
    public function hasActiveConsent(Patient $patient, string $declaredName, ?string $version = null): bool
    {
        $targetVersion = $version ?? $this->currentVersion();

        $latestConsent = PatientConsent::query()
            ->where('patient_id', $patient->id)
            ->where('consent_type', 'kvkk')
            ->where('policy_version', $targetVersion)
            ->where('declared_name', $declaredName)
            ->orderByDesc('consented_at')
            ->orderByDesc('id')
            ->first();

        return $latestConsent !== null && $latestConsent->status === 'accepted';
    }

    /**
     * Normalize whitespace and validate strict English/Turkish Kimlik/Passport full name.
     * Preserves original Turkish/Latin casing (never applies strtolower/strtoupper/ucwords).
     */
    public function normalizeAndValidateName(string $rawInput): ?string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($rawInput));
        if ($normalized === null || $normalized === '') {
            return null;
        }

        $length = mb_strlen($normalized, 'UTF-8');
        if ($length < 5 || $length > 100) {
            return null;
        }

        if (preg_match('/^[A-Za-zÇçĞğİıÖöŞşÜü]+(?:[ \'-][A-Za-zÇçĞğİıÖöŞşÜü]+)+$/u', $normalized) !== 1) {
            return null;
        }

        $words = explode(' ', $normalized);
        if (count($words) < 2) {
            return null;
        }

        $firstWordLetters = preg_replace('/[\'-]/u', '', $words[0]) ?? '';
        $lastWordLetters = preg_replace('/[\'-]/u', '', $words[count($words) - 1]) ?? '';

        if (mb_strlen($firstWordLetters, 'UTF-8') < 2 || mb_strlen($lastWordLetters, 'UTF-8') < 2) {
            return null;
        }

        return $normalized;
    }
}
