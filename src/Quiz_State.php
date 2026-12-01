<?php
declare(strict_types=1);
namespace TutorLMS\ContentDrip;
defined('ABSPATH') || exit;

/**
 * Evaluate only attempts with evidence of submission. The native Tutor aggregate
 * can turn a started attempt with null marks into a pass at a zero threshold.
 * Progress (submission) and assessment (pass) are distinct decisions.
 */
final class Quiz_State {
    public static function evaluate(array $attempts, float $passingGrade): array {
        $submitted=false;
        $passed=false;
        $active=false;
        $pending=false;
        $retry=false;
        foreach ($attempts as $attempt) {
            $status=$attempt['attempt_status']??null;
            $result=$attempt['result']??null;
            if ($status==='attempt_started') {
                $active=true;
                continue;
            }
            $ended=$attempt['attempt_ended_at']??null;
            if (!is_string($ended)||$ended===''||$ended==='0000-00-00 00:00:00') {
                $retry=true;
                continue;
            }
            $graded=in_array($result,['pass','fail'],true);
            if ($status==='review_required'||($status==='attempt_ended'&&$result==='pending')) {
                $submitted=true;
                $pending=true;
                continue;
            }
            // Tutor timeout/abandon can finalize an empty attempt without grading.
            // A legacy ended row without result needs evidence of answered questions.
            $legacy=$status==='attempt_ended'&&($result===null||$result==='')&&(int)($attempt['total_answered_questions']??0)>0;
            if (!in_array($status,['attempt_ended','attempt_timeout'],true)||(!$graded&&!$legacy)) {
                $retry=true;
                continue;
            }
            $submitted=true;
            $total=$attempt['total_marks']??null;
            $earned=$attempt['earned_marks']??null;
            if (!is_numeric($total)||!is_numeric($earned)||(float)$total<=0||(float)$earned<0) {
                $pending=true;
                continue;
            }
            // Match Tutor's current passing grade and whole-percent comparison,
            // but never let an unsubmitted or ungraded attempt satisfy it.
            $percent=round(100*(float)$earned/(float)$total);
            if ($percent >= $passingGrade) $passed=true;
            else $retry=true;
        }
        $state=$passed?'completed':($active?'quiz_in_progress':($pending?'quiz_pending':($retry?'quiz_failed':'unattempted')));
        return ['state'=>$state,'submitted'=>$submitted,'passed'=>$passed,'available'=>true];
    }
}
