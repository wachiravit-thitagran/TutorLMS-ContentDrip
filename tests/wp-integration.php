<?php
use TutorLMS\ContentDrip\Admin;
use TutorLMS\ContentDrip\Plugin;
function tlcd_check($ok,string $name):void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS: $name\n";
}
$admin=get_user_by('login','admin');
wp_set_current_user($admin->ID);
$student=wp_insert_user(['user_login'=>'tlcd_learner','user_pass'=>wp_generate_password(),'role'=>'subscriber']);
tlcd_check(is_int($student),'student created');
$course=wp_insert_post(['post_type'=>'courses','post_title'=>'Drip fixture','post_status'=>'publish','post_author'=>$admin->ID],true);
$t1=wp_insert_post(['post_type'=>'topics','post_title'=>'Week 1','post_parent'=>$course,'post_status'=>'publish'],true);
$t2=wp_insert_post(['post_type'=>'topics','post_title'=>'Week 2','post_parent'=>$course,'post_status'=>'publish'],true);
$l1=wp_insert_post(['post_type'=>'lesson','post_title'=>'One','post_parent'=>$t1,'post_status'=>'publish'],true);
$l2=wp_insert_post(['post_type'=>'lesson','post_title'=>'Two','post_parent'=>$t2,'post_status'=>'publish'],true);
foreach ([$course,$t1,$t2,$l1,$l2] as $id) tlcd_check(is_int($id)&&$id>0,'fixture created');
update_post_meta($course,Plugin::META,['enabled'=>true,'expected_topics'=>4,'expected_activities'=>4,'rules'=>[$t1=>['mode'=>'open'],$t2=>['mode'=>'manual','manual_open'=>false]]]);
$policy=Plugin::config($course);
tlcd_check(!is_wp_error($policy),'policy saved');
wp_set_current_user($student);
tlcd_check(!Plugin::locked($l1,$student),'first lesson open');
tlcd_check(Plugin::locked($l2,$student),'second lesson locked');
$decision=Plugin::decision($l2,$student);
tlcd_check($decision['locked']&&$decision['course_id']===$course&&$decision['topic_id']===$t2&&$decision['release_at']===null,'locked lesson decision resolves topic and course');
$view=Plugin::denialView($decision);
tlcd_check($view['button']['url']===get_permalink($course)&&$view['message']===Plugin::message(),'locked notice links to course using shared decision');
$scheduled=$policy;
$scheduled['rules'][$t2]=['mode'=>'scheduled','release_at'=>time()+3600];
update_post_meta($course,Plugin::META,$scheduled);
$decision=Plugin::decision($l2,$student);
tlcd_check($decision['locked']&&$decision['release_at']===$scheduled['rules'][$t2]['release_at'],'scheduled notice uses same release timestamp as access');
tlcd_check(Plugin::topicOpen($t2,$student,$decision['release_at']),'topic opens at exact scheduled boundary');
update_post_meta($course,Plugin::META,$policy);
tlcd_check(!apply_filters('tutor_validate_lesson_complete',true,$student,$l2),'lesson complete blocked');
tlcd_check(!apply_filters('tutor_course/single/content/show_permalink',true,$l2),'sidebar locked');
tlcd_check(is_wp_error(apply_filters('tutor_user_can_complete_course',true,$student,$course)),'course completion blocked');
update_user_meta($student,'_tutor_completed_lesson_id_'.$l1,time());
$s=Plugin::stats($course,$student);
tlcd_check($s['completed_percent']===25&&$s['total_count']===4,'planned denominator');
tlcd_check(!Plugin::eligible($course,$student),'missing topics block eligibility');
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>false])),'student cannot edit policy');
wp_set_current_user($admin->ID);
tlcd_check(!Plugin::locked($l2,$admin->ID),'editor preview');
tlcd_check(Plugin::locked($l2,$admin->ID,false),'eligibility ignores editor bypass');

// The management screen must render persisted rules and not mutate the policy.
$_GET['course_id']=$course;
$before=Plugin::config($course);
ob_start();Admin::page();$markup=ob_get_clean();
tlcd_check(str_contains($markup,'id="tlcd-policy"'),'admin policy form rendered');
tlcd_check(str_contains($markup,'id="tlcd-planned-topics"')&&str_contains($markup,'id="tlcd-course-builder"')&&!str_contains($markup,'id="tlcd-add-plan"'),'per-topic plan uses Course Builder only');
tlcd_check(!str_contains($markup,'id="tlcd-bulk"')&&!str_contains($markup,'id="tlcd-apply-schedule"'),'weekly schedule control removed');
tlcd_check(str_contains($markup,'id="tlcd-mode-'.$t1.'"')&&str_contains($markup,'id="tlcd-date-'.$t1.'"')&&str_contains($markup,'id="tlcd-mode-'.$t2.'"')&&str_contains($markup,'id="tlcd-date-'.$t2.'"'),'individual topic scheduling retained');
tlcd_check(str_contains($markup,'data-topic="'.$t1.'"')&&str_contains($markup,'data-topic="'.$t2.'"'),'topic rows rendered');
tlcd_check(Plugin::config($course)===$before,'rendering does not mutate saved policy');
tlcd_check(str_contains($markup,'data-state="open"')&&str_contains($markup,'data-state="locked"'),'persisted release states rendered');

// Legacy targets are protected; a new plan must use actual Course Builder IDs.
$rules=[$t1=>['mode'=>'open'],$t2=>['mode'=>'manual']];
$badPlan=[['topic_id'=>$t1,'title'=>'Week 1','expected_activities'=>1],['topic_id'=>$t2,'title'=>'Week 2','expected_activities'=>1]];
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'plan'=>$badPlan,'rules'=>$rules])),'legacy targets cannot silently shrink');
$fake=$badPlan;$fake[]=['topic_id'=>0,'title'=>'Fake','expected_activities'=>2];
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'plan'=>$fake,'rules'=>$rules,'reconcile_legacy'=>true])),'new placeholder topic rejected');
// Same operations as Tutor Course Builder: insert real topics, update title/order, add activities.
$t3=wp_insert_post(['post_type'=>'topics','post_title'=>'Week 3','post_parent'=>$course,'post_status'=>'publish'],true);
$t4=wp_insert_post(['post_type'=>'topics','post_title'=>'Week 4','post_parent'=>$course,'post_status'=>'publish'],true);
tlcd_check(is_int($t3)&&is_int($t4),'real empty topics created through WordPress');
tlcd_check(Plugin::locked($t3,$student,false)&&Plugin::locked($t4,$student,false),'new topics default to locked');
$plan=[['topic_id'=>$t1,'title'=>'Week 1','expected_activities'=>1],['topic_id'=>$t2,'title'=>'Week 2','expected_activities'=>3],
    ['topic_id'=>$t3,'title'=>'Week 3','expected_activities'=>2],['topic_id'=>$t4,'title'=>'Week 4','expected_activities'=>4]];
$policy=Admin::update($course,['enabled'=>true,'plan'=>$plan,'rules'=>$rules]);
tlcd_check(!is_wp_error($policy)&&$policy['expected_activities']===10&&$policy['expected_topics']===4,'real topic targets derive total of ten');
tlcd_check(Plugin::stats($course,$student)['completed_percent']===10,'per-topic progress does not assume equal weights');
tlcd_check(Plugin::planSummary($course)['missing_activities']===8,'empty real topics reserve activities');
$before=Plugin::config($course);
wp_update_post(['ID'=>$t2,'post_title'=>'Week 2 renamed','menu_order'=>10]);
$l3=wp_insert_post(['post_type'=>'lesson','post_title'=>'Additional closed lesson','post_parent'=>$t2,'post_status'=>'publish'],true);
$q3=wp_insert_post(['post_type'=>'tutor_quiz','post_title'=>'Additional closed quiz','post_parent'=>$t2,'post_status'=>'publish'],true);
tlcd_check(is_int($l3)&&is_int($q3),'created lesson and quiz under closed topic');
tlcd_check(Plugin::config($course)===$before,'Course Builder edits do not overwrite release policy');
tlcd_check(Plugin::locked($l2,$student)&&Plugin::locked($l3,$student)&&Plugin::locked($q3,$student),'renamed topic and newly added activities stay locked');
tlcd_check(!apply_filters('tutor_validate_lesson_complete',true,$student,$l3),'new lesson completion blocked');
tlcd_check(!Plugin::eligible($course,$student),'empty real topics and locked content block completion');
$dup=$plan;$dup[]=$plan[0];
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'plan'=>$dup,'rules'=>$rules])),'duplicate topic rejected');
$wrong=$plan;$wrong[0]['topic_id']=999999999;
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'plan'=>$wrong,'rules'=>$rules])),'unknown topic rejected');
$policy=Admin::update($course,['enabled'=>true,'expected_topics'=>4,'expected_activities'=>10,'rules'=>$rules]);
tlcd_check(!is_wp_error($policy)&&count($policy['plan'])===4,'legacy API update preserves explicit plan');
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'expected_topics'=>2,'expected_activities'=>2,'rules'=>$rules])),'legacy API cannot replace explicit targets');
ob_start();Admin::page();$markup=ob_get_clean();
tlcd_check(str_contains($markup,'Week 3')&&str_contains($markup,'Week 4')&&!str_contains($markup,'id="tlcd-plan-template"'),'only real curriculum topic targets rendered');
tlcd_check(str_contains($markup,'id="tlcd-planned-activities">10</strong>'),'calculated total rendered');
tlcd_check(str_contains($markup,'Week 2 renamed'),'renamed topic title reflected');
// A previously saved missing reservation is preserved until an explicit reconciliation.
$old=Plugin::config($course);
$old['plan'][]=['topic_id'=>0,'title'=>'Old future reservation','expected_activities'=>2];
$old['expected_topics']=5;$old['expected_activities']=12;
update_post_meta($course,Plugin::META,$old);
tlcd_check(is_wp_error(Admin::update($course,['enabled'=>true,'plan'=>$plan,'rules'=>$rules])),'obsolete reservation requires explicit reconciliation');
tlcd_check(Plugin::config($course)===$old,'obsolete reservation not silently lost');
$policy=Admin::update($course,['enabled'=>true,'plan'=>$plan,'rules'=>$rules,'reconcile_legacy'=>true]);
tlcd_check(!is_wp_error($policy)&&count($policy['plan'])===4,'explicit reconciliation keeps only real topics');
tlcd_check(Plugin::locked($l3,$student)&&Plugin::locked($q3,$student),'reconciliation does not unlock closed topic');


// Disposable real Tutor quiz records. Strict mode must distinguish submitting
// a quiz from satisfying its passing grade; 0 is a legitimate threshold/score.
global $wpdb;
$quizCourse=wp_insert_post(['post_type'=>'courses','post_title'=>'Quiz submission fixture','post_status'=>'publish','post_author'=>$admin->ID],true);
$quizTopic=wp_insert_post(['post_type'=>'topics','post_title'=>'Quiz topic','post_parent'=>$quizCourse,'post_status'=>'publish'],true);
$quiz=wp_insert_post(['post_type'=>'tutor_quiz','post_title'=>'Zero threshold pre-test','post_parent'=>$quizTopic,'post_status'=>'publish'],true);
foreach ([$quizCourse,$quizTopic,$quiz] as $id) tlcd_check(is_int($id)&&$id>0,'quiz fixture created');
update_post_meta($quizCourse,Plugin::META,['enabled'=>true,'rules'=>[$quizTopic=>['mode'=>'open']]]);
update_post_meta($quiz,'tutor_quiz_option',['passing_grade'=>0]);
$opts=(array)get_option('tutor_option',[]);
update_option('tutor_option',array_replace($opts,['course_completion_process'=>'strict']));
$attemptTable=$wpdb->prefix.'tutor_quiz_attempts';
tlcd_check($wpdb->insert($attemptTable,['course_id'=>$quizCourse,'quiz_id'=>$quiz,'user_id'=>$student,'attempt_status'=>'attempt_started','attempt_started_at'=>'2026-01-01 10:00:00'])===1,'native started attempt seeded');
$attemptId=(int)$wpdb->insert_id;
tlcd_check(Plugin::quizState($quiz,$student)['state']==='quiz_in_progress','started zero threshold quiz is actionable not passed');
tlcd_check(Plugin::stats($quizCourse,$student)['completed_count']===0&&!Plugin::eligible($quizCourse,$student),'started quiz does not count as completion');
tlcd_check(is_wp_error(apply_filters('tutor_user_can_complete_course',true,$student,$quizCourse)),'completion action rejects a started quiz');
tlcd_check(!apply_filters('tlcd_course_completion_allowed',true,$quizCourse,$student),'certificate eligibility rejects a started quiz');
$wpdb->update($attemptTable,['attempt_status'=>'attempt_ended','result'=>'pass','total_marks'=>10,'earned_marks'=>0,'total_answered_questions'=>10,'attempt_ended_at'=>'2026-01-01 10:05:00'],['attempt_id'=>$attemptId]);
tlcd_check(Plugin::quizState($quiz,$student)['passed'],'actual zero score submitted at 0% passes');
tlcd_check(Plugin::stats($quizCourse,$student)['completed_count']===1&&Plugin::eligible($quizCourse,$student),'confirmed zero score submission permits strict completion');
update_post_meta($quiz,'tutor_quiz_option',['passing_grade'=>70]);
tlcd_check(Plugin::stats($quizCourse,$student)['completed_count']===1&&!Plugin::eligible($quizCourse,$student),'failed submitted quiz remains progress but blocks strict completion');
$wpdb->insert($attemptTable,['course_id'=>$quizCourse,'quiz_id'=>$quiz,'user_id'=>$student,'attempt_status'=>'attempt_started','attempt_started_at'=>'2026-01-02 10:00:00']);
tlcd_check(!Plugin::quizState($quiz,$student)['passed']&&!Plugin::eligible($quizCourse,$student),'started retry cannot satisfy strict assessment');
update_post_meta($quiz,'tutor_quiz_option',['passing_grade'=>0]);
tlcd_check(Plugin::quizState($quiz,$student)['passed']&&Plugin::eligible($quizCourse,$student),'previous valid pass survives a later started retry');

// Survey: five-level choices plus an open-ended answer, submitted through Tutor's own grading code.
$survey=wp_insert_post(['post_type'=>'tutor_quiz','post_title'=>'Survey','post_parent'=>$quizTopic,'post_status'=>'publish'],true);
$questionTable=$wpdb->prefix.'tutor_quiz_questions';$optionTable=$wpdb->prefix.'tutor_quiz_question_answers';
$wpdb->insert($questionTable,['quiz_id'=>$survey,'question_title'=>'Level','question_type'=>'single_choice','question_mark'=>1,'question_settings'=>serialize([]),'question_order'=>1]);
$choice=(int)$wpdb->insert_id;
$levels=[];
foreach ([5,4,3,2,1] as $level) {
    $wpdb->insert($optionTable,['belongs_question_id'=>$choice,'belongs_question_type'=>'single_choice','answer_title'=>(string)$level,'is_correct'=>1]);
    $levels[$level]=(int)$wpdb->insert_id;
}
$wpdb->insert($questionTable,['quiz_id'=>$survey,'question_title'=>'Why','question_type'=>'open_ended','question_mark'=>1,'question_settings'=>serialize([]),'question_order'=>2]);
$open=(int)$wpdb->insert_id;
\Tutor\Cache\TutorCache::set('tutor_get_course_contents_by_'.$quizCourse,false); // Cached before the survey existed.
$submitSurvey=static function(int $grade) use($wpdb,$attemptTable,$quizCourse,$survey,$student,$choice,$open,$levels):object {
    update_post_meta($survey,'tutor_quiz_option',['passing_grade'=>$grade]);
    $wpdb->insert($attemptTable,['course_id'=>$quizCourse,'quiz_id'=>$survey,'user_id'=>$student,'attempt_status'=>'attempt_started','attempt_started_at'=>'2026-01-03 10:00:00','attempt_info'=>serialize(['passing_grade'=>$grade])]);
    $id=(int)$wpdb->insert_id;
    \TUTOR\Quiz::manage_attempt_answers([$id=>['quiz_question_ids'=>[$choice,$open],'quiz_question'=>[$choice=>$levels[2],$open=>'Synthetic answer']]],tutor_utils()->get_attempt($id),$id,$quizCourse,$student);
    return tutor_utils()->get_attempt($id);
};
$graded=$submitSurvey(70);
tlcd_check($graded->attempt_status==='review_required'&&$graded->result==='pending'&&!Plugin::eligible($quizCourse,$student),'open-ended answer in a graded quiz still waits for review');
$wpdb->delete($attemptTable,['attempt_id'=>$graded->attempt_id]);
$done=$submitSurvey(0);
tlcd_check($done->attempt_status==='attempt_ended'&&$done->result==='pass'&&(float)$done->earned_marks===2.0,'survey passes on submission whatever level is chosen');
tlcd_check(Plugin::quizState($survey,$student)['passed']&&Plugin::eligible($quizCourse,$student),'submitted survey permits strict completion');
wp_set_current_user($student);
tlcd_check(\Tutor\Models\CourseModel::can_complete_course($quizCourse,$student),'Tutor strict mode accepts the submitted survey');
wp_set_current_user($admin->ID);
$given=$wpdb->get_col($wpdb->prepare("SELECT given_answer FROM {$wpdb->prefix}tutor_quiz_attempt_answers WHERE quiz_attempt_id=%d ORDER BY question_id",$done->attempt_id));
tlcd_check($given===[(string)$levels[2],'Synthetic answer'],'survey answers are stored unchanged');
update_option('tutor_option',$opts);

$inspect=['course_id'=>$quizCourse,'quiz_id'=>$quiz,'user_id'=>$student];
$diagnostic=TutorLMS\ContentDrip\Abilities::inspectQuiz($inspect);
tlcd_check(!is_wp_error($diagnostic)&&$diagnostic['assessment']['passed']&&$diagnostic['passing_grade']===0.0,'diagnostic returns the same effective assessment decision');
tlcd_check(is_wp_error(TutorLMS\ContentDrip\Abilities::inspectQuiz(array_replace($inspect,['course_id'=>$course]))),'diagnostic rejects foreign quiz');
wp_set_current_user($student);
tlcd_check(is_wp_error(TutorLMS\ContentDrip\Abilities::inspectQuiz($inspect)),'student cannot inspect administrative quiz state');
wp_set_current_user($admin->ID);
