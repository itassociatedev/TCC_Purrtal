<?php

namespace App\Support;

use App\Models\AssetAssignment;
use Illuminate\Support\Collection;

/** Wording the accountability PDFs print about an assignment's acknowledgment and issue date. */
final class AcknowledgmentText
{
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
        $remarks = trim((string) $remarks);
        $ack = self::forRow($row);
        if ($ack === '') {
            return $remarks;
        }

        return $remarks === '' ? $ack : $remarks.' / '.$ack;
    }
}
