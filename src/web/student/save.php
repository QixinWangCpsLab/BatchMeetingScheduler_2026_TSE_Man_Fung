<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';
require_once __DIR__ . '/copy.php';

try {
    if (($_SESSION['actor'] ?? '') === 'teacher') {
        redirect_to('admin/index.php');
    }
    $student = current_student();
    if ($student === null) {
        redirect_to(($_SESSION['actor'] ?? '') === 'student' ? 'student/index.php' : 'index.php');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        redirect_to('student/exam.php');
    }
    require_post_csrf();
    $result = student_save_times($student, $_POST['choices'] ?? []);
    if (!empty($result['highlight'])) {
        $_SESSION['student_just_saved'] = 1;
    }
    if (!empty($result['ok']) || !wants_json()) {
        $result['redirect'] = 'student/exam.php';
    }
    respond($result);
} catch (Throwable $e) {
    page_fail($e);
}

function student_save_times(array $student, mixed $rawChoices): array
{
    $ids = [];
    if (is_array($rawChoices)) {
        foreach ($rawChoices as $choice) {
            if (is_string($choice) && trim($choice) !== '') {
                $ids[] = trim($choice);
            }
        }
    }
    $examId = (string) $student['exam_id'];
    $studentId = (string) $student['student_id'];
    $now = hk_now()->format('Y-m-d H:i:s');

    try {
        return db_tx(static function () use ($examId, $studentId, $ids, $now): array {
            $exam = db_one('SELECT * FROM exam WHERE exam_id = ? FOR UPDATE', [$examId]);
            if ($exam === null) {
                return ['ok' => false, 'message' => student_not_on_exam_line()];
            }
            $membership = db_one(
                'SELECT group_id FROM group_member WHERE student_id = ? AND exam_id = ?',
                [$studentId, $examId]
            );
            if ($membership === null) {
                return ['ok' => false, 'message' => student_not_on_exam_line()];
            }
            $groupId = (string) $membership['group_id'];
            $group = db_one('SELECT * FROM project_group WHERE group_id = ? FOR UPDATE', [$groupId]);
            $still = db_one(
                'SELECT 1 AS present FROM group_member WHERE group_id = ? AND student_id = ? AND exam_id = ?',
                [$groupId, $studentId, $examId]
            );
            $account = db_one(
                'SELECT display_name, is_active FROM student_account WHERE student_id = ? AND exam_id = ? FOR UPDATE',
                [$studentId, $examId]
            );
            if ($group === null || $still === null || $account === null || (int) $account['is_active'] !== 1) {
                return ['ok' => false, 'message' => student_not_on_exam_line()];
            }
            $count = (int) db_value('SELECT COUNT(*) FROM group_member WHERE group_id = ?', [$groupId]);
            if ($exam['status'] === 'draft') {
                return ['ok' => false, 'message' => student_draft_line()];
            }
            if ($exam['status'] === 'completed') {
                return ['ok' => false, 'message' => student_finished_line($count)];
            }
            $seat = db_one('SELECT assignment_id FROM assignment WHERE group_id = ? FOR UPDATE', [$groupId]);
            if ($seat !== null) {
                return ['ok' => false, 'message' => student_already_line($count)];
            }
            $round = db_one(
                'SELECT * FROM exam_round
                 WHERE exam_id = ? AND status = "open" AND deadline > ?
                 ORDER BY round_index ASC
                 LIMIT 1
                 FOR UPDATE',
                [$examId, $now]
            );
            if ($round === null) {
                return ['ok' => false, 'message' => student_round_closed_line()];
            }
            $limit = (int) $exam['preference_limit'];
            if ($ids === []) {
                return ['ok' => false, 'message' => student_need_one_line()];
            }
            if (count($ids) > $limit) {
                return ['ok' => false, 'message' => student_limit_line($count, $limit)];
            }
            $seen = [];
            foreach ($ids as $id) {
                if (!$id || !is_uuid($id)) {
                    return ['ok' => false, 'message' => student_unknown_time_line()];
                }
                if (isset($seen[$id])) {
                    return ['ok' => false, 'message' => student_once_line()];
                }
                $seen[$id] = true;
            }
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $slots = db_all(
                'SELECT timeslot_id, exam_id, status FROM exam_timeslot WHERE timeslot_id IN (' . $placeholders . ') ORDER BY timeslot_id FOR UPDATE',
                $ids
            );
            $byId = [];
            foreach ($slots as $slot) {
                $byId[(string) $slot['timeslot_id']] = $slot;
            }
            foreach ($ids as $id) {
                $slot = $byId[$id] ?? null;
                if ($slot === null || (string) $slot['exam_id'] !== $examId) {
                    return ['ok' => false, 'message' => student_unknown_time_line()];
                }
                if ((string) $slot['status'] !== 'available') {
                    return ['ok' => false, 'message' => student_taken_line()];
                }
            }
            $currents = db_all(
                'SELECT submission_id FROM preference_submission
                 WHERE round_id = ? AND group_id = ? AND status = "current"
                 ORDER BY submitted_at ASC, submission_id ASC
                 FOR UPDATE',
                [$round['round_id'], $groupId]
            );
            $latestId = $currents === [] ? '' : (string) $currents[count($currents) - 1]['submission_id'];
            $oldIds = [];
            if ($latestId !== '') {
                $oldRows = db_all(
                    'SELECT timeslot_id FROM preference_choice WHERE submission_id = ? ORDER BY priority ASC',
                    [$latestId]
                );
                foreach ($oldRows as $old) {
                    $oldIds[] = (string) $old['timeslot_id'];
                }
            }
            if ($oldIds === $ids) {
                return ['ok' => true, 'message' => student_same_line(), 'highlight' => false];
            }
            if ($currents !== []) {
                $currentIds = array_map(static fn (array $row): string => (string) $row['submission_id'], $currents);
                $marks = implode(', ', array_fill(0, count($currentIds), '?'));
                db_exec(
                    'UPDATE preference_submission SET status = "superseded" WHERE submission_id IN (' . $marks . ')',
                    $currentIds
                );
            }
            $submissionId = uuid_v7();
            db_exec(
                'INSERT INTO preference_submission
                    (submission_id, round_id, group_id, submitted_by_student_id, status, submitted_at)
                 VALUES (?, ?, ?, ?, "current", ?)',
                [$submissionId, $round['round_id'], $groupId, $studentId, $now]
            );
            $priority = 1;
            foreach ($ids as $id) {
                db_exec(
                    'INSERT INTO preference_choice (choice_id, submission_id, timeslot_id, priority) VALUES (?, ?, ?, ?)',
                    [uuid_v7(), $submissionId, $id, $priority]
                );
                $priority++;
            }
            $verb = $currents === [] ? 'sent a list' : 'replaced the list';
            audit_write(
                $examId,
                (string) $round['round_id'],
                null,
                null,
                'preference_submitted',
                (string) $account['display_name'] . ' (' . $studentId . ') ' . $verb . ' for ' . (string) $group['display_name'] . '.'
            );
            return [
                'ok' => true,
                'message' => $currents === [] ? 'Times saved.' : 'Times changed.',
                'highlight' => true,
            ];
        });
    } catch (Throwable $e) {
        $text = $e->getMessage();
        if (str_contains($text, 'uq_submission_slot') || str_contains($text, 'uq_submission_priority')) {
            return ['ok' => false, 'message' => student_once_line()];
        }
        if (db_is_conflict($e)) {
            return ['ok' => false, 'message' => 'Someone else just saved these times. Reload and try again.'];
        }
        throw $e;
    }
}
