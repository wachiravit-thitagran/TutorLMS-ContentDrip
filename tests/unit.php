<?php
define('ABSPATH',__DIR__);
require __DIR__.'/../src/Policy.php';
require __DIR__.'/../src/Quiz_State.php';
use TutorLMS\ContentDrip\Quiz_State;
use TutorLMS\ContentDrip\Policy;
function check($ok,string $name):void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS: $name\n";
}
check(Policy::released(['mode'=>'open'],100,null),'open');
check(!Policy::released([],100,null),'unconfigured locked');
check(Policy::released(['mode'=>'manual','manual_open'=>true],100,null),'manual open');
check(!Policy::released(['mode'=>'scheduled','release_at'=>200],199,null),'before schedule');
check(Policy::released(['mode'=>'scheduled','release_at'=>200],200,null),'at schedule');
check(!Policy::released(['mode'=>'scheduled'],100,null),'missing date');
check(!Policy::released(['mode'=>'enrollment','days'=>7],999999,null),'missing enrollment');
check(!Policy::released(['mode'=>'enrollment','days'=>7],100+7*86400-1,100),'before enrollment delay');
check(Policy::released(['mode'=>'enrollment','days'=>7],100+7*86400,100),'enrollment boundary');
check(!Policy::released(['mode'=>'unknown'],100,null),'unknown mode');
for ($w=1;$w<=4;$w++) check(Policy::progress(12,$w*3,4,4,12,$w<4)['completed_percent']===$w*25,'week '.$w.' progress');
check(Policy::progress(6,3,2,4,12,true)['completed_percent']===25,'two topics created, four planned');
check(Policy::progress(6,6,2,4,12,false)['completed_percent']===50,'missing future topics');
check(Policy::progress(6,6,2,4,0,false)['completed_percent']<100,'reserve missing topics');
check(Policy::progress(6,6,2,2,6,true)['completed_percent']<100,'locked empty topic');
check(Policy::progress(201,200,4,4,201,false)['completed_percent']===99,'no rounded 100');
check(Policy::progress(0,0,0,4,12,true)['completed_percent']===0,'empty course');

$p=[['topic_id'=>1,'title'=>'One','expected_activities'=>3],['topic_id'=>2,'title'=>'Two','expected_activities'=>5],['topic_id'=>0,'title'=>'Three','expected_activities'=>2],['topic_id'=>0,'title'=>'Four','expected_activities'=>4]];
$s=Policy::summarizePlan($p,[1=>3,2=>5]);
check($s['expected_activities']===14&&$s['expected_topics']===4,'unequal per-topic plan sums 3+5+2+4');
check(Policy::progress(8,3,2,$s['expected_topics'],$s['expected_activities'],true)['completed_percent']===21,'first topic has unequal progress weight');
$s=Policy::summarizePlan($p,[1=>5,2=>3]);
check($s['expected_activities']===16&&$s['missing_activities']===8,'extra activity in one topic cannot cover another topic deficit');
$s=Policy::summarizePlan($p,[1=>3,2=>5,3=>1]);
check($s['expected_activities']===15&&$s['missing_topics']===2,'new unlinked topic counts separately until explicitly linked');
$p[2]['topic_id']=3;
$s=Policy::summarizePlan($p,[1=>3,2=>5,3=>1]);
check($s['expected_activities']===14&&$s['missing_topics']===1,'explicit binding consumes the reserved future topic once');
$s=Policy::summarizePlan($p,[1=>3,3=>1]);
check($s['expected_activities']===14&&$s['missing_topics']===2,'deleted or unpublished topic retains its reservation');
$s=Policy::summarizePlan([],[1=>0]);
check($s['expected_activities']===1&&$s['actual_activities']===0,'empty topic reserves an activity');

check(Policy::releaseStatus(['mode'=>'scheduled','release_at'=>200],199,null)===['released'=>false,'mode'=>'scheduled','release_at'=>200],'scheduled decision includes opening time');
check(Policy::releaseStatus(['mode'=>'enrollment','days'=>7],100,100)['release_at']===100+7*86400,'relative decision includes learner opening time');
check(Policy::releaseStatus(['mode'=>'enrollment','days'=>7],999999,null)['release_at']===null,'relative decision with no enrollment has no opening date');
check(Policy::releaseStatus(['mode'=>'manual'],100,null)['release_at']===null,'manual lock has no fabricated opening date');

$started=['attempt_status'=>'attempt_started','result'=>null,'earned_marks'=>null,'total_marks'=>null,'attempt_ended_at'=>null];
$zero=['attempt_status'=>'attempt_ended','result'=>'pass','earned_marks'=>0,'total_marks'=>10,'total_answered_questions'=>10,'attempt_ended_at'=>'2026-01-01 12:00:00'];
check(Quiz_State::evaluate([$started],0)['state']==='quiz_in_progress'&&!Quiz_State::evaluate([$started],0)['submitted'],'zero threshold does not pass a started attempt');
check(Quiz_State::evaluate([$zero],0)['passed']&&Quiz_State::evaluate([$zero],0)['submitted'],'zero score submitted at zero threshold passes');
check(Quiz_State::evaluate([$zero,$started],0)['passed'],'later started retry cannot erase a previous pass');
$failed=array_replace($zero,['result'=>'fail','earned_marks'=>2]);
check(Quiz_State::evaluate([$failed,$started],70)['state']==='quiz_in_progress'&&!Quiz_State::evaluate([$failed,$started],70)['passed'],'started retry cannot pass after an earlier failure');
check(Quiz_State::evaluate([$failed],70)['submitted']&&!Quiz_State::evaluate([$failed],70)['passed'],'failed submission is counted separately from passing');
$pending=array_replace($zero,['attempt_status'=>'review_required','result'=>'pending']);
check(Quiz_State::evaluate([$pending],0)['state']==='quiz_pending'&&!Quiz_State::evaluate([$pending],0)['passed'],'pending review cannot pass at zero threshold');
$abandoned=array_replace($zero,['result'=>null,'total_answered_questions'=>0]);
check(!Quiz_State::evaluate([$abandoned],0)['submitted'],'ungraded abandoned attempt is not a submission');
$timedout=array_replace($abandoned,['attempt_status'=>'attempt_timeout']);
check(!Quiz_State::evaluate([$timedout],0)['passed'],'ungraded timeout cannot pass at zero threshold');
$legacy=array_replace($zero,['result'=>null]);
check(Quiz_State::evaluate([$legacy],0)['passed'],'legacy ended answered attempt with zero marks may pass');
check(!Quiz_State::evaluate([array_replace($zero,['attempt_ended_at'=>null])],0)['passed'],'missing completion timestamp cannot pass');
check(!Quiz_State::evaluate([array_replace($zero,['earned_marks'=>null])],0)['passed'],'missing score is not zero score');

check(!Policy::released(['mode'=>'manual','manual_open'=>false],999999,null),'manual closure remains locked');
check(!Policy::released(['mode'=>'scheduled','release_at'=>200],199,1),'old enrollment cannot bypass absolute schedule');
check(Policy::released(['mode'=>'scheduled','release_at'=>200],200,null),'absolute schedule independent of enrollment');
check(Policy::progress(4,4,4,4,4,true)['completed_percent']<100,'closed topic cannot report 100 from stale completion');
check(Policy::progress(4,4,4,4,4,false)['completed_percent']===100,'all released and completed topics permit 100');

// Video gate: [pre-quiz 1, video lesson 2, post-quiz 3, text lesson 4, quiz 5]
$topic=[['id'=>1,'type'=>'tutor_quiz','video'=>false,'completed'=>false],['id'=>2,'type'=>'lesson','video'=>true,'completed'=>false],
    ['id'=>3,'type'=>'tutor_quiz','video'=>false,'completed'=>false],['id'=>4,'type'=>'lesson','video'=>false,'completed'=>false],['id'=>5,'type'=>'tutor_quiz','video'=>false,'completed'=>false]];
check(Policy::videoGate($topic,1)===0,'pre-test before the video stays open');
check(Policy::videoGate($topic,3)===2,'post-test waits for the unwatched video lesson');
check(Policy::videoGate($topic,5)===2,'later quiz also waits for the earlier video lesson');
$topic[1]['completed']=true;
check(Policy::videoGate($topic,3)===0,'post-test opens after the video lesson completes');
check(Policy::videoGate($topic,5)===0,'lesson without video never gates a quiz');
check(Policy::videoGate($topic,99)===0,'quiz outside the topic list is not gated here');

// Watch time: heartbeats every ~10s while playing; credit is wall time capped per beat.
$w=Policy::watchBeat([],1000);
check($w['sec']===0,'first beat only starts the clock');
$w=Policy::watchBeat($w,1010);
check($w['sec']===10,'beat 10s later credits 10s');
$w=Policy::watchBeat($w,1310);
check($w['sec']===20,'gap after a pause credits at most one beat');
$w=Policy::watchBeat($w,1305);
check($w['sec']===20&&$w['at']===1305,'clock going backwards credits nothing');
check(!Policy::watchedEnough(20,275.0),'seeking to the end of a 275s video is not enough');
check(!Policy::watchedEnough(219,275.0),'one second below 80% fails');
check(Policy::watchedEnough(220,275.0),'80% of the duration counts as watched');
check(!Policy::watchedEnough(500,0.0),'unknown duration fails closed');
