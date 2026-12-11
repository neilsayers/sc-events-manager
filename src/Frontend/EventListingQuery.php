<?php

namespace SCEventsManager\Frontend;

use SCEventsManager\Calendar\EventOccurrences;

/**
 * Turns [sc_events] shortcode attributes into a filtered, sorted,
 * limited list of occurrences. Recurring events are expanded from
 * their stored rule on the fly (see EventOccurrences), which has no
 * natural "next N regardless of frequency" query — so "future"/"past"
 * resolve to a generous but bounded window (18 months) and limit=""
 * truncates the sorted result afterwards, rather than trying to
 * stream exactly N occurrences from a rule that might repeat forever.
 */
final class EventListingQuery
{
    private const WINDOW_MONTHS = 18;

    public function __construct(private EventOccurrences $occurrences)
    {
    }

    /**
     * @param array<string, mixed> $atts Already-merged shortcode_atts() output.
     * @return array<int, array<string, mixed>>
     */
    public function run(array $atts): array
    {
        $range = (string) $atts['range'];
        // The site's own date, not the server's (WordPress runs PHP in UTC).
        $today = new \DateTimeImmutable(\current_datetime()->format('Y-m-d'));

        [$rangeStart, $rangeEnd, $descending] = $this->resolveRange($range, $today, (string) ($atts['month'] ?? ''));

        $postTypes = $atts['type'] !== ''
            ? \array_filter(\array_map('trim', \explode(',', (string) $atts['type'])))
            : null;

        $occurrences = $this->occurrences->forRange($rangeStart, $rangeEnd, [
            'post_types' => $postTypes === null ? null : \array_values($postTypes),
            'post_status' => 'publish',
            'venue_id' => (int) $atts['venue'] ?: null,
            'taxonomy' => (string) $atts['taxonomy'] ?: null,
            'term' => (string) $atts['term'] ?: null,
            'include_cancelled' => \filter_var($atts['show_cancelled'], \FILTER_VALIDATE_BOOLEAN),
        ]);

        $occurrences = $this->filterByEventSpan($occurrences, $range, $today->format('Y-m-d'));

        if ($range === 'current') {
            $occurrences = \array_map([$this, 'showWholeSpan'], $occurrences);
            \usort(
                $occurrences,
                static fn (array $a, array $b): int => [$a['date'], $a['start_time']] <=> [$b['date'], $b['start_time']]
            );
        } elseif (\filter_var($atts['combine_multidate_events'] ?? false, \FILTER_VALIDATE_BOOLEAN)) {
            $occurrences = $this->combineMultidateEvents($occurrences);
        }

        if ($descending) {
            $occurrences = \array_reverse($occurrences);
        }

        $limit = (int) $atts['limit'];

        if ($limit > 0) {
            $occurrences = \array_slice($occurrences, 0, $limit);
        }

        return $occurrences;
    }

    /**
     * "past", "current" and "future" describe the event as a whole: a
     * multi-day event that has started but not finished is current only,
     * so its elapsed days aren't listed as past, nor its remaining days
     * as future.
     *
     * @param array<int, array<string, mixed>> $occurrences
     * @return array<int, array<string, mixed>>
     */
    private function filterByEventSpan(array $occurrences, string $range, string $today): array
    {
        if ($range === 'past') {
            $keep = static fn (array $o): bool => $o['event_end_date'] < $today;
        } elseif ($range === 'future') {
            $keep = static fn (array $o): bool => $o['event_start_date'] > $today;
        } else {
            return $occurrences;
        }

        return \array_values(\array_filter($occurrences, $keep));
    }

    /**
     * Stamps a current multi-day event with its full date range (it was
     * queried for today only).
     *
     * @param array<string, mixed> $occurrence
     * @return array<string, mixed>
     */
    private function showWholeSpan(array $occurrence): array
    {
        if ($occurrence['event_end_date'] > $occurrence['event_start_date']) {
            $occurrence['date'] = $occurrence['event_start_date'];
            $occurrence['end_date'] = $occurrence['event_end_date'];
        }

        return $occurrence;
    }

    /**
     * A multi-day event expands into one occurrence per date it runs
     * (see EventOccurrences) — that's right for a calendar, but wrong
     * for a listing, which should show it once on its first day with
     * a date range. Groups by event_id (occurrences for the same
     * event aren't necessarily adjacent in the input, since another
     * event's occurrence can fall on one of its dates), keeps the
     * first occurrence per group, and stamps it with 'end_date' when
     * the group has more than one date so the renderer knows to show
     * a range instead of a single day.
     *
     * @param array<int, array<string, mixed>> $occurrences Sorted by date then start time.
     * @return array<int, array<string, mixed>> Re-sorted the same way, one row per event.
     */
    private function combineMultidateEvents(array $occurrences): array
    {
        $byEvent = [];

        foreach ($occurrences as $occurrence) {
            $byEvent[$occurrence['event_id']][] = $occurrence;
        }

        $combined = [];

        foreach ($byEvent as $group) {
            $first = $group[0];

            // Only a genuine contiguous multi-day date range collapses to
            // one row — a recurring event (weekly/monthly/daily) legitimately
            // occurs more than once and each occurrence stays its own row.
            if (\count($group) > 1 && $first['is_multi_day_range']) {
                $first['end_date'] = $group[\count($group) - 1]['date'];
            }

            $combined[] = $first;
        }

        \usort(
            $combined,
            static fn (array $a, array $b): int => [$a['date'], $a['start_time']] <=> [$b['date'], $b['start_time']]
        );

        return $combined;
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: bool} [start, end, descending]
     */
    private function resolveRange(string $range, \DateTimeImmutable $today, string $month = ''): array
    {
        return match ($range) {
            'past' => [$today->modify('-'.self::WINDOW_MONTHS.' months'), $today->modify('-1 day'), true],
            // month defaults to the current calendar month, same as
            // before — an explicit "YYYY-MM" (e.g. a "What's on" page
            // paging to next/previous month) targets that month
            // instead. Anything malformed falls back to this month
            // rather than erroring, since a bad value here is a
            // caller bug, not a reason to break the listing.
            'month' => $this->resolveMonth($month, $today),
            'week' => [$today->modify('monday this week'), $today->modify('sunday this week'), false],
            'current' => [$today, $today, false],
            default => [$today->modify('+1 day'), $today->modify('+'.self::WINDOW_MONTHS.' months'), false], // 'future'
        };
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: bool}
     */
    private function resolveMonth(string $month, \DateTimeImmutable $today): array
    {
        $anchor = $today;

        if (\preg_match('/^(\d{4})-(\d{2})$/', $month, $matches)) {
            try {
                $anchor = new \DateTimeImmutable("{$matches[1]}-{$matches[2]}-01");
            } catch (\Exception) {
                $anchor = $today;
            }
        }

        return [$anchor->modify('first day of this month'), $anchor->modify('last day of this month'), false];
    }
}
