<?php

namespace App\Http\Controllers;

use App\Support\BusinessStatement;
use Illuminate\Http\Request;

/** The Business statement: CSV or PDF of Business-tagged payments in a date range. */
class StatementController extends Controller
{
    public function business(Request $request)
    {
        $data = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'month' => 'nullable|date_format:Y-m', 'format' => 'nullable|in:csv,pdf,json']);
        if (! empty($data['month'])) {
            $data['from'] = $data['month'].'-01';
            $data['to'] = \Illuminate\Support\Carbon::parse($data['month'].'-01')->endOfMonth()->toDateString();
        }
        [$from, $to] = BusinessStatement::range($data['from'] ?? null, $data['to'] ?? null);
        $rows = BusinessStatement::rows($request->user(), $from, $to);
        $name = 'sharet-business-statement-'.$from->format('Ymd').'-'.$to->format('Ymd');

        return match ($data['format'] ?? 'csv') {
            'pdf' => BusinessStatement::pdf($request->user(), $rows, $from, $to, $name),
            'json' => response()->json(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'count' => count($rows), 'data' => $rows]),
            default => BusinessStatement::csv($rows, $name),
        };
    }
}
