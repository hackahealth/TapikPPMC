<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Evidence gate for direct WBS approvals. Inputs must be locked database records,
 * not client-supplied minutes/observations. The per-visit template snapshot and
 * its saved row values are the only acceptable minutes source.
 */
final class FieldProgressEvidenceService
{
    /** Validate every requested leaf before any approval is recorded. */
    public static function validateBatch(array $visit, int $projectId, string $date, array $wbsCodes, array $leaves, array $checks, ?array $minutes): array
    {
        $visitId = (int)($visit['id'] ?? 0);
        if ($visitId < 1 || (int)($visit['project_id'] ?? 0) !== $projectId ||
            ($visit['status'] ?? '') !== 'approved' || substr((string)($visit['checkin_at'] ?? ''),0,10) !== $date) {
            throw new \DomainException('approved_visit_and_date_required');
        }
        $out = [];
        foreach ($wbsCodes as $code) {
            $wbs = (string)$code;
            $leaf = $leaves[$wbs] ?? null;
            if (!$leaf || (int)($leaf['project_id'] ?? 0) !== $projectId ||
                (string)($leaf['wbs_code'] ?? '') !== $wbs || (int)($leaf['is_leaf'] ?? 0) !== 1) {
                throw new \DomainException('unknown_wbs_leaf');
            }
            $ids = [];
            foreach ($checks as $check) {
                if ((int)($check['visit_id'] ?? 0) === $visitId &&
                    ($check['wbs_code'] ?? null) === $wbs && (int)($check['id'] ?? 0) > 0) {
                    $ids[] = (int)$check['id'];
                }
            }
            $evidence = $ids ? ['source'=>'visit_check','check_ids'=>$ids] : self::savedMinutesEvidence($visit,$wbs,$minutes);
            if ($evidence === null) throw new \DomainException('wbs_not_in_visit');
            $out[$wbs] = ['previous'=>(float)$leaf['approved_progress'],'evidence'=>$evidence];
        }
        return $out;
    }

    private static function savedMinutesEvidence(array $visit, string $wbs, ?array $minutes): ?array
    {
        if (!$minutes || (int)($minutes['id'] ?? 0) < 1 ||
            (int)($minutes['visit_id'] ?? 0) !== (int)$visit['id'] ||
            empty($minutes['updated_at']) ||
            (!empty($visit['reviewed_at']) && (string)$minutes['updated_at'] > (string)$visit['reviewed_at'])) {
            return null;
        }
        // Never use MinutesService::forVisit/resolve: they may instantiate a template
        // or auto-populate header/footer values. Only genuinely saved observations qualify.
        $definition = json_decode((string)($minutes['definition_json'] ?? ''),true);
        $values = json_decode((string)($minutes['values_json'] ?? ''),true);
        $rows = $definition['rows'] ?? null;
        $saved = $values['rows'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !is_array($saved)) return null;
        $matches = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row) || ($row['wbs'] ?? null) !== $wbs) continue;
            $observation = $saved[$i] ?? null;
            // "0" and any actual nonblank observation are evidence, not a progress value.
            // Reject whitespace, invisible/control-only text and malformed non-string values.
            if (!is_string($observation) || preg_match('/[^\p{Z}\p{C}\s]/u',$observation) !== 1) continue;
            $matches[] = ['row_number'=>$i+1,'observation_sha256'=>hash('sha256',$observation)];
        }
        return $matches ? ['source'=>'visit_minutes','minutes_id'=>(int)$minutes['id'],'rows'=>$matches] : null;
    }
}
