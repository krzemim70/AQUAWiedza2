<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** Odbiornik raportów naruszeń Content-Security-Policy (format csp-report i reports+json). */
class CspReportController
{
    private const MAX_BYTES = 16384;

    private const MAX_REPORTS_PER_REQUEST = 5;

    public function __invoke(Request $request): Response
    {
        $rawBody = $request->getContent();
        if (strlen($rawBody) > self::MAX_BYTES) {
            return response()->noContent(413);
        }

        if (trim($rawBody) === '') {
            return response()->noContent();
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            return response()->noContent();
        }

        $reports = $this->extractReports($decoded);
        foreach (array_slice($reports, 0, self::MAX_REPORTS_PER_REQUEST) as $report) {
            Log::warning('Raport naruszenia CSP.', [
                'document_uri' => $this->sanitizeUri($report['document-uri'] ?? $report['documentURL'] ?? null),
                'violated_directive' => $this->truncate($report['violated-directive'] ?? null, 120),
                'effective_directive' => $this->truncate($report['effective-directive'] ?? $report['effectiveDirective'] ?? null, 120),
                'blocked_uri' => $this->sanitizeUri($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'source_file' => $this->sanitizeUri($report['source-file'] ?? $report['sourceFile'] ?? null),
                'line_number' => $this->toInt($report['line-number'] ?? $report['lineNumber'] ?? null),
                'disposition' => $this->truncate($report['disposition'] ?? null, 32),
            ]);
        }

        return response()->noContent();
    }

    /**
     * @param  array<mixed>  $decoded
     * @return list<array<string, mixed>>
     */
    private function extractReports(array $decoded): array
    {
        if (isset($decoded['csp-report']) && is_array($decoded['csp-report'])) {
            /** @var array<string, mixed> $single */
            $single = $decoded['csp-report'];

            return [$single];
        }

        if (! array_is_list($decoded)) {
            return [];
        }

        $reports = [];
        foreach ($decoded as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (($item['type'] ?? null) === 'csp-violation' && isset($item['body']) && is_array($item['body'])) {
                /** @var array<string, mixed> $body */
                $body = $item['body'];
                $reports[] = $body;
            }
        }

        return $reports;
    }

    private function sanitizeUri(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $withoutQuery = preg_replace('/[?#].*$/', '', $trimmed) ?? $trimmed;

        return $this->truncate($withoutQuery, 300);
    }

    private function truncate(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }

    private function toInt(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }
}
