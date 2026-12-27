<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function student_many(int $count): bool
{
    return $count >= 2;
}

function student_time_title(int $count): string
{
    return student_many($count) ? "Your group's time" : 'Your time';
}

function student_finished_line(int $count): string
{
    return student_many($count)
        ? 'This exam is finished. Your group does not have a time.'
        : 'This exam is finished. You do not have a time.';
}

function student_already_line(int $count): string
{
    return student_many($count) ? 'Your group already has a time.' : 'You already have a time.';
}

function student_not_given_line(int $count): string
{
    return student_many($count) ? 'Your group was not given a time.' : 'You were not given a time.';
}

function student_no_choice_line(int $count): string
{
    return student_many($count) ? 'Your group did not choose any times.' : 'You did not choose any times.';
}

function student_saved_line(int $count): string
{
    return student_many($count) ? "Your group's times are saved." : 'Your times are saved.';
}

function student_limit_line(int $count, int $limit): string
{
    $noun = $limit === 1 ? 'time' : 'times';
    if (student_many($count)) {
        return 'Your group can choose ' . $limit . ' ' . $noun . '.';
    }
    return 'You can choose ' . $limit . ' ' . $noun . '.';
}

function student_length_line(int $minutes): string
{
    $noun = $minutes === 1 ? 'minute' : 'minutes';
    return 'Each time is ' . $minutes . ' ' . $noun . '.';
}

function student_not_on_exam_line(): string
{
    return 'You are not on this exam yet. Ask the person running it.';
}

function student_draft_line(): string
{
    return 'This exam is not open yet.';
}

function student_round_closed_line(): string
{
    return 'This round is no longer open.';
}

function student_need_one_line(): string
{
    return 'Choose at least one time.';
}

function student_taken_line(): string
{
    return 'That time is already taken. Remove it and choose another.';
}

function student_unknown_time_line(): string
{
    return 'Choose a time from this exam.';
}

function student_once_line(): string
{
    return 'Choose each time once.';
}

function student_same_line(): string
{
    return 'These times are already saved.';
}

function student_choice_bit(int $count, int $priority): string
{
    $whose = student_many($count) ? "your group's " : 'your ';
    return 'This was ' . $whose . ordinal_choice($priority) . '.';
}

function student_assignment_line(int $count, string $source, ?int $priority): string
{
    if ($source === 'manual' && $priority === null) {
        return student_many($count)
            ? 'A teacher set this time. It was not one your group chose.'
            : 'A teacher set this time. It was not one you chose.';
    }
    if ($source === 'manual' || $source === 'sealed') {
        $line = 'A teacher set this time.';
        return $priority === null ? $line : $line . ' ' . student_choice_bit($count, $priority);
    }
    if ($priority === null) {
        return 'Given out when the round closed.';
    }
    return student_choice_bit($count, $priority);
}

function student_open_lines(int $count, string $groupName, int $roundIndex, string $deadline, string $mode): array
{
    $lines = ['Round ' . $roundIndex . ' is open until ' . $deadline . '.'];
    $lines[] = student_many($count)
        ? 'Choose the times for ' . $groupName . '.'
        : 'Choose the times you want.';
    $lines[] = '1 is the time you want most.';
    if ($mode === 'sealed') {
        $lines[] = 'Times are not given out from these choices yet.';
        if (student_many($count)) {
            $lines[] = 'Anyone in the group can save.';
        }
        return $lines;
    }
    $lines[] = student_many($count)
        ? 'Anyone in the group can save. Saving does not take a time.'
        : 'Saving does not take a time.';
    return $lines;
}

function student_change_title(int $count, string $groupName): string
{
    if (student_many($count)) {
        return 'Change the times for ' . $groupName . '?';
    }
    return 'Change your times?';
}

function student_change_body(int $count, string $groupName, string $mode): string
{
    if (student_many($count)) {
        $text = 'This changes the times for everyone in ' . $groupName
            . '. Saving now puts your group behind groups who already saved. ';
    } else {
        $text = 'Saving now puts you behind people who already saved. ';
    }
    if ($mode === 'sealed') {
        return $text . 'Times are not given out from these choices yet.';
    }
    return $text . 'Your time is given out when the round closes.';
}

function student_saved_by_line(int $count, bool $self, string $name, string $when): string
{
    if (!student_many($count) || $self) {
        return 'You saved these times on ' . $when . '.';
    }
    return 'Saved by ' . $name . ' on ' . $when . '.';
}

function student_closed_lines(
    int $count,
    int $roundIndex,
    string $when,
    bool $sealed,
    bool $matched,
    bool $hadChoices,
    bool $hadSubmission
): array {
    if ($sealed) {
        if (!$hadSubmission) {
            return [student_no_choice_line($count), 'Times are not given out from these choices yet.'];
        }
        return [student_saved_line($count), 'Times are not given out from these choices yet.'];
    }
    $round = 'Round ' . $roundIndex . ' closed on ' . $when . '.';
    if (!$matched) {
        if (!$hadSubmission) {
            return [$round, student_no_choice_line($count)];
        }
        return [
            $round,
            student_saved_line($count),
            'Times are given out after the round closes.',
            'Earlier choices go first.',
        ];
    }
    return [
        student_not_given_line($count),
        $hadChoices ? 'The times you chose were taken.' : student_no_choice_line($count),
    ];
}

function student_upcoming_line(int $roundIndex, string $opens, string $closes): string
{
    return 'Round ' . $roundIndex . ' opens ' . $opens . ' and closes ' . $closes . '.';
}

function student_result_line(int $roundIndex): string
{
    return 'You will see your time after Round ' . $roundIndex . ' closes. It may not be ready at that exact minute.';
}

function student_later_line(int $count, int $roundIndex, string $opens, string $closes): string
{
    $when = 'Round ' . $roundIndex . ' opens ' . $opens . ' and closes ' . $closes . '.';
    return (student_many($count) ? 'If your group does not get a time, ' : 'If you do not get a time, ') . $when;
}
