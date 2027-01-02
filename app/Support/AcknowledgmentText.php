<?php

namespace App\Support;

use App\Models\AssetAssignment;
use Illuminate\Support\Collection;

/** Wording the accountability PDFs print about an assignment's acknowledgment and issue date. */
final class AcknowledgmentText
{
    /** What a person agrees to, on the site and on paper. */
    public const STATEMENT = 'I acknowledge that the above asset(s) are assigned to me and I am responsible for their safekeeping and proper use. I understand that I must report any loss, damage, or transfer of the asset(s) to the IT Department immediately. Upon separation from the company or reassignment, I will return the asset(s) in good condition, subject to final inspection.';

    public static function forRow(?AssetAssignment $row): string
    {
        if (!$row?->acknowledged_at) {
            return '';
        }

        $date = $row->acknowledged_at->format('M j, Y');

        return $row->acknowledgment_method === 'in_app'
            ? "Acknowledged electronically on {$date}"
            : "Acknowledged on paper on {$date}";
    }

    /** Earliest assigned_at among the rows, as the form's "date issued"; null when there are none. */
    public static function dateIssued(Collection $rows): ?string
    {
        $earliest = $rows->filter()->pluck('assigned_at')->filter()->min();

        return $earliest?->format('F j, Y');
    }

    /** The remarks cell with the acknowledgment line added on its own sentence. */
    public static function remarksWith(?string $remarks, ?AssetAssignment $row): string
    {
        // Acknowledgment is retired: remarks print as written (the supervisor's approval replaces it).
        return trim((string) $remarks);
    }
}
