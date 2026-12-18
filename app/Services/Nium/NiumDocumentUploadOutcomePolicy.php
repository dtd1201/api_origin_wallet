<?php

namespace App\Services\Nium;

/** Backend-owned outcome contracts and a separate, explicit-Admin technical retry policy. */
class NiumDocumentUploadOutcomePolicy
{
    public const DIRECT_UPLOAD_TRANSPORT = ['attempt_limit' => 1, 'follow_redirects' => false, 'verify_tls' => true];
    private const MAX_HTML_BYTES = 16384;
    private const STANDARD_UPLOAD_PATH = '/api/v1/client/[REDACTED]/files';
    private const CHALLENGE_REFERENCE = 'https://developers.cloudflare.com/cloudflare-challenges/challenge-types/challenge-pages/detect-response/';
    private const PRE_ORIGIN_REFERENCE = 'https://developers.cloudflare.com/cloudflare-challenges/challenge-types/challenge-pages/';

    /**
     * No available Nium business-error contract establishes non-creation for the retained 403s.
     * Add a rule only after reviewing provider documentation for the exact endpoint, status and
     * response semantics. File details by an already known File ID cannot reconcile a missing ID.
     * Deliberately no runtime configuration, issuer enrollment or generic force-retry switch.
     */
    protected function rejectionContracts(): array
    {
        return [];
    }

    /** Called only after retained body/header hashes and lengths pass. No DOM, JS or network execution. */
    public function inspectResponse(string $raw, array $headers, ?string $contentType): ?array
    {
        $mediaType = $this->mediaType($this->singleHeader($headers, 'content-type'));
        if ($mediaType === 'text/html') {
            if ($this->mediaType($contentType) !== 'text/html' || strlen($raw) > self::MAX_HTML_BYTES
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $raw)
                || ! preg_match('/\A\s*(?:<!doctype\s+html\s*>\s*)?<html\b[^>]*>.*<\/html>\s*\z/isD', $raw)) return null;
            return ['format' => 'html', 'json' => []];
        }
        // HTML cannot be smuggled in as JSON through inconsistent content-type metadata.
        if ($this->mediaType($contentType) === 'text/html') return null;
        try {
            $json = json_decode($raw, true, 40, JSON_THROW_ON_ERROR);
            return is_array($json) && ! array_is_list($json) ? ['format' => 'json', 'json' => $json] : null;
        } catch (\JsonException) {
            return null;
        }
    }

    /** Internal classification only; never expose retained HTML, headers or Ray IDs to the Admin. */
    public function classify(array $proof): string
    {
        $status = (int) $proof['log']->response_status;
        if ($proof['log']->is_success === true && $status >= 200 && $status < 300
            && ($proof['response_format'] ?? null) === 'json'
            && \Illuminate\Support\Str::isUuid(is_string($proof['response']['id'] ?? null) ? $proof['response']['id'] : '')
            && in_array($proof['response']['state'] ?? null, ['AVAILABLE', 'PROCESSING'], true)
            && (data_get($proof['document']->metadata, 'nium_file_id') === null
                || data_get($proof['document']->metadata, 'nium_file_id') === $proof['response']['id'])) return 'successful_owned_upload';
        $basis = $this->recoveryBasis($proof);
        if ($basis !== null) return $basis['classification'] ?? 'nium_business_rejection';
        if (($proof['response_format'] ?? null) === 'html' && $this->looksLikeCloudflare($proof)) return 'gateway_origin_unresolved';
        if ($proof['log']->is_success === false && $status >= 400 && $status < 500
            && ! in_array($status, [408, 409, 425, 429], true)
            && ($proof['response_format'] ?? null) === 'json') return 'nium_json_error_unresolved';
        return 'ambiguous_transport_or_http_response';
    }

    public function unresolvedCondition(array $proof): string
    {
        if ($this->classify($proof) !== 'gateway_origin_unresolved') return 'file_upload_non_creation_unproven';
        return 'gateway_technical_evidence_unverified';
    }

    /** Retry permission is deliberately distinct from proof of remote non-creation. */
    public function recoveryBasis(array $proof): ?array
    {
        return ($proof['response_format'] ?? null) === 'html'
            ? $this->technicalRetryBasis($proof) : $this->rejectionBasis($proof);
    }

    public function technicalRetryBasis(array $proof): ?array
    {
        if ($proof['log']->is_success !== false || (int) $proof['log']->response_status !== 403
            || $proof['log']->request_url !== self::STANDARD_UPLOAD_PATH
            || ($proof['endpoint_https'] ?? null) !== true
            || ($proof['response_format'] ?? null) !== 'html'
            || ($this->inspectResponse($proof['raw_response'], $proof['evidence']->response_headers,
                $proof['evidence']->response_content_type)['format'] ?? null) !== 'html'
            || strtolower((string) $this->singleHeader($proof['evidence']->response_headers, 'server')) !== 'cloudflare'
            || preg_match('/\A[a-f0-9]{16}-[a-z]{3}\z/iD', (string) $this->singleHeader($proof['evidence']->response_headers, 'cf-ray')) !== 1
            || ! $this->challengeStructure($proof)
            // A possible File ID in HTML must be reconciled, never interpreted as absent.
            || $this->htmlHasFileIdentifier($proof['raw_response'])) return null;
        return $this->technicalBasis();
    }

    public function htmlHasFileIdentifier(string $raw): bool
    {
        return preg_match('/\b[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\b/i', $raw) === 1
            || preg_match('/\b(?:fileId|file_id|nium_file_id)\s*[\'"\s]*[:=]\s*[^\s<]+/i', $raw) === 1;
    }

    private function technicalBasis(): array
    {
        $policy = ['id' => 'cloudflare_html_403_explicit_admin_retry_v1', 'endpoint_path' => self::STANDARD_UPLOAD_PATH,
            'http_status' => 403, 'content_type' => 'text/html', 'server' => 'cloudflare',
            'ray' => 'single_header_matching_single_body_parameter',
            'body' => 'bounded_html_403_title_heading_nium_content_and_challenge_platform',
            'max_html_bytes' => self::MAX_HTML_BYTES, 'remote_outcome' => 'unknown'];
        return ['contract_id' => $policy['id'], 'contract_sha256' => self::fingerprint($policy),
            'endpoint_path' => self::STANDARD_UPLOAD_PATH, 'http_status' => 403,
            'classification' => 'verified_cloudflare_technical_failure',
            'response_semantics' => 'explicit_admin_retry_with_remote_outcome_unknown'];
    }

    public function rejectionBasis(array $proof): ?array
    {
        if ($proof['log']->is_success !== false) return null;
        $status = (int) $proof['log']->response_status;
        if ($status < 400 || $status >= 500 || in_array($status, [408, 409, 425, 429], true)) return null;
        if (($proof['response_format'] ?? null) === 'html') {
            if ($status !== 403 || $proof['log']->request_url !== self::STANDARD_UPLOAD_PATH
                || ($this->inspectResponse($proof['raw_response'], $proof['evidence']->response_headers,
                    $proof['evidence']->response_content_type)['format'] ?? null) !== 'html'
                || ! $this->challengeHeaders($proof) || ! $this->directTransport($proof)
                || ! str_contains($proof['raw_response'], '/cdn-cgi/challenge-platform/scripts/precursor/main.js')
                || ! $this->challengeStructure($proof)) return null;
            return $this->gatewayBasis();
        }
        if (($proof['response_format'] ?? null) !== 'json') return null;
        $matches = [];
        foreach ($this->rejectionContracts() as $contract) {
            if (($contract['http_status'] ?? null) !== $status || ! is_array($contract['response'] ?? null)
                || ! is_string($contract['id'] ?? null) || ! is_string($contract['reference'] ?? null)
                || ($contract['endpoint_path'] ?? null) !== $proof['log']->request_url
                || self::fingerprint($contract['response']) !== self::fingerprint($proof['response'])) continue;
            $matches[] = ['contract_id' => $contract['id'], 'reference' => $contract['reference'],
                'contract_sha256' => self::fingerprint($contract), 'http_status' => $status,
                'endpoint_path' => $proof['log']->request_url,
                'response_semantics' => 'rejected_without_file_creation'];
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Historical receipts depend on the same reviewed backend contract, never on an Admin assertion. */
    public function recognizes(array $basis): bool
    {
        if (($basis['contract_id'] ?? null) === 'cloudflare_html_403_explicit_admin_retry_v1') {
            return self::fingerprint($basis) === self::fingerprint($this->technicalBasis());
        }
        if (($basis['contract_id'] ?? null) === 'cloudflare_interstitial_pre_origin_v1') {
            return self::fingerprint($basis) === self::fingerprint($this->gatewayBasis());
        }
        $matches = array_filter($this->rejectionContracts(), static fn ($contract) => is_array($contract)
            && ($contract['id'] ?? null) === ($basis['contract_id'] ?? null)
            && ($contract['reference'] ?? null) === ($basis['reference'] ?? null)
            && ($contract['http_status'] ?? null) === ($basis['http_status'] ?? null)
            && ($contract['endpoint_path'] ?? null) === ($basis['endpoint_path'] ?? null)
            && self::fingerprint($contract) === ($basis['contract_sha256'] ?? null)
            && ($basis['response_semantics'] ?? null) === 'rejected_without_file_creation');
        return count($matches) === 1;
    }

    private function gatewayBasis(): array
    {
        $contract = ['id' => 'cloudflare_interstitial_pre_origin_v1', 'reference' => self::CHALLENGE_REFERENCE,
            'behavior_reference' => self::PRE_ORIGIN_REFERENCE, 'endpoint_path' => self::STANDARD_UPLOAD_PATH,
            'http_status' => 403, 'content_type' => 'text/html', 'cf-mitigated' => 'challenge',
            'server' => 'cloudflare', 'ray' => 'one_valid_header_matching_one_body_parameter',
            'body' => 'bounded_complete_html_403_title_heading_content_and_precursor_markers',
            'max_html_bytes' => self::MAX_HTML_BYTES, 'transport' => self::DIRECT_UPLOAD_TRANSPORT];
        return ['contract_id' => $contract['id'], 'reference' => self::CHALLENGE_REFERENCE,
            'behavior_reference' => self::PRE_ORIGIN_REFERENCE, 'contract_sha256' => self::fingerprint($contract),
            'http_status' => 403, 'endpoint_path' => self::STANDARD_UPLOAD_PATH,
            'response_semantics' => 'blocked_before_origin_without_file_creation',
            'classification' => 'verified_pre_origin_gateway_rejection'];
    }

    private function directTransport(array $proof): bool
    {
        // Historical captures without this fact are not retroactively blessed by today's HTTP settings.
        foreach ($proof['evidence']->response_headers as $name => $_) {
            if (strtolower((string) $name) === 'location') return false;
        }
        return ($proof['endpoint_https'] ?? null) === true
            && is_array($proof['request']['transport'] ?? null)
            && self::fingerprint($proof['request']['transport']) === self::fingerprint(self::DIRECT_UPLOAD_TRANSPORT);
    }

    private function challengeHeaders(array $proof): bool
    {
        $headers = $proof['evidence']->response_headers;
        return $this->singleHeader($headers, 'cf-mitigated') === 'challenge'
            && strtolower((string) $this->singleHeader($headers, 'server')) === 'cloudflare'
            && preg_match('/\A[a-f0-9]{16}-[a-z]{3}\z/iD', (string) $this->singleHeader($headers, 'cf-ray')) === 1
            && $this->mediaType($this->singleHeader($headers, 'content-type')) === 'text/html';
    }

    private function challengeStructure(array $proof): bool
    {
        $raw = $proof['raw_response'];
        $headerRay = (string) $this->singleHeader($proof['evidence']->response_headers, 'cf-ray');
        $ray = explode('-', $headerRay)[0];
        preg_match_all('/Cloudflare Ray ID\s*:\s*(?:<[^>]+>\s*)*([a-f0-9]{16}(?:-[a-z]{3})?)/i', $raw, $visibleRays);
        foreach ($visibleRays[1] as $visibleRay) {
            if (strtolower($visibleRay) !== strtolower(str_contains($visibleRay, '-') ? $headerRay : $ray)) return false;
        }
        // Bounded structural inspection only; no script execution or challenge-link requests.
        return preg_match_all('/<title\b[^>]*>\s*403 Forbidden\s*<\/title>/i', $raw) === 1
            && preg_match_all('/<h1\b[^>]*>\s*403 Forbidden\s*<\/h1>/i', $raw) === 1
            && str_contains($raw, 'document-storage.nium.com/cdn-cgi/content')
            && str_contains($raw, '/cdn-cgi/challenge-platform/')
            && preg_match_all('/window\.__CF\$cv\$params\s*=\s*\{\s*r\s*:\s*[\'"]([a-f0-9]{16})[\'"]/i', $raw, $matches) === 1
            && strtolower($matches[1][0]) === strtolower($ray);
    }

    private function looksLikeCloudflare(array $proof): bool
    {
        // Diagnostic classification only. No combination of these hints authorizes a retry.
        return $this->singleHeader($proof['evidence']->response_headers, 'cf-mitigated') !== null
            || $this->singleHeader($proof['evidence']->response_headers, 'cf-ray') !== null
            || str_contains($proof['raw_response'], 'window.__CF$cv$params')
            || str_contains($proof['raw_response'], '/cdn-cgi/challenge-platform/');
    }

    private function singleHeader(array $headers, string $name): ?string
    {
        $matches = [];
        foreach ($headers as $key => $values) {
            if (strtolower((string) $key) !== $name) continue;
            if (! is_array($values) || ! array_is_list($values) || count($values) !== 1
                || ! is_string($values[0]) || strlen($values[0]) > 1024
                || preg_match('/[\r\n\x00]/', $values[0])) return null;
            $matches[] = trim($values[0]);
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function mediaType(?string $value): string
    {
        return strtolower(trim(explode(';', (string) $value, 2)[0]));
    }

    public static function fingerprint(array $value): string
    {
        $sort = static function (array $row) use (&$sort): array {
            if (! array_is_list($row)) ksort($row);
            foreach ($row as $key => $item) if (is_array($item)) $row[$key] = $sort($item);
            return $row;
        };
        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
