<?php
/**
 * Native WordPress/Tutor LMS HTTP fixture, for disposable CI installations only.
 */
use TutorLMS\ContentDrip\Admin;
use TutorLMS\ContentDrip\Plugin;
use Tutor\Models\EnrollmentModel;
use Tutor\Models\CourseModel;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Use a disposable local WordPress installation');
}
function native_check($ok,string $message):void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function native_post(string $type,string $title,int $parent,int $author,string $body='',int $order=0):int {
    $id=wp_insert_post(['post_type'=>$type,'post_status'=>'publish','post_title'=>$title,
        'post_parent'=>$parent,'post_author'=>$author,'post_content'=>$body,'menu_order'=>$order],true);
    native_check(is_int($id)&&$id>0,'created '.$title);
    return $id;
}
function native_policy(int $course,array $rules):void {
    wp_set_current_user(get_user_by('login','admin')->ID);
    $saved=Admin::update($course,['enabled'=>true,'rules'=>$rules]);
    native_check(!is_wp_error($saved),'saved policy through Admin API');
}
function native_enroll(int $course,int $user):void {
    wp_set_current_user($user);
    $id=EnrollmentModel::do_enroll($course,0,$user);
    native_check($id>0,'native enrollment created');
    // Tutor 4.2.1 memoizes the earlier enrollment miss for this PHP request.
    // Verify the native persisted record here, then verify the native lookup
    // in a fresh WP-CLI request before exercising HTTP routes.
    $record=get_post($id);
    native_check($record && $record->post_type===EnrollmentModel::POST_TYPE
        && $record->post_status===EnrollmentModel::STATUS_COMPLETED
        && (int)$record->post_parent===$course && (int)$record->post_author===$user,
        'native enrollment record persisted with correct status and ownership');
}
$phase=getenv('TLCD_TEST_PHASE');
$file=getenv('TLCD_FIXTURE_FILE');
if (!$file) throw new RuntimeException('Fixture path required');
global $wpdb;

if ($phase==='setup') {
    $admin=get_user_by('login','admin');
    wp_set_current_user($admin->ID);
    $opts=(array)get_option('tutor_option',[]);
    update_option('tutor_option',array_replace($opts,['course_completion_process'=>'strict',
        'auto_course_complete_on_all_lesson_completion'=>false]));
    $student=wp_insert_user(['user_login'=>'tlcd_http_student','user_pass'=>getenv('TLCD_FIXTURE_PASSWORD'),'role'=>'subscriber']);
    $other=wp_insert_user(['user_login'=>'tlcd_http_other','user_pass'=>getenv('TLCD_FIXTURE_PASSWORD'),'role'=>'subscriber']);
    native_check(is_int($student)&&is_int($other),'two test learners created');
    $course=native_post('courses','CI four week course',0,$admin->ID);
    update_post_meta($course,'_tutor_is_public_course','yes');
    update_post_meta($course,\TUTOR\Course::COURSE_PRICE_TYPE_META,'free');
    $topics=[];$lessons=[];$rules=[];$markers=[];
    for($i=0;$i<4;$i++){
        $t=native_post('topics','CI Week '.($i+1),$course,$admin->ID,'',$i);
        $marker='TLCD_FIXTURE_BODY_WEEK_'.($i+1);
        $l=native_post('lesson','CI Lesson '.($i+1),$t,$admin->ID,$marker);
        $topics[]=$t;$lessons[]=$l;$markers[]=$marker;
        $rules[$t]=['mode'=>$i===0?'open':'manual'];
    }
    native_policy($course,$rules);
    native_enroll($course,$student);
    native_enroll($course,$other);
    $qc=native_post('courses','CI quiz course',0,$admin->ID);
    update_post_meta($qc,'_tutor_is_public_course','yes');
    update_post_meta($qc,\TUTOR\Course::COURSE_PRICE_TYPE_META,'free');
    $qt=native_post('topics','CI quiz topic',$qc,$admin->ID);
    $q=native_post('tutor_quiz','CI quiz',$qt,$admin->ID);
    update_post_meta($q,'tutor_quiz_option',['passing_grade'=>0,'max_questions_for_take_quiz'=>1,
        'attempts_allowed'=>3,'time_limit'=>['time_value'=>0,'time_type'=>'minutes']]);
    native_check($wpdb->insert($wpdb->prefix.'tutor_quiz_questions',[
        'quiz_id'=>$q,'question_title'=>'CI fixture question','question_type'=>'true_false',
        'question_mark'=>10,'question_order'=>1])===1,'native quiz question created');
    native_policy($qc,[$qt=>['mode'=>'manual']]);
    native_enroll($qc,$student);
    $vc=native_post('courses','CI video course',0,$admin->ID);
    update_post_meta($vc,'_tutor_is_public_course','yes');
    update_post_meta($vc,\TUTOR\Course::COURSE_PRICE_TYPE_META,'free');
    $vt=native_post('topics','CI video topic',$vc,$admin->ID);
    $vl=native_post('lesson','CI video lesson',$vt,$admin->ID,'',1);
    update_post_meta($vl,'_video',['source'=>'youtube','source_youtube'=>'https://www.youtube.com/watch?v=ci','poster'=>'',
        'runtime'=>['hours'=>'00','minutes'=>'05','seconds'=>'00']]);
    $vq=native_post('tutor_quiz','CI post-test',$vt,$admin->ID,'',2);
    wp_set_current_user($admin->ID);
    native_check(!is_wp_error(Admin::update($vc,['enabled'=>true,'require_video'=>true,'rules'=>[$vt=>['mode'=>'open']]])),'saved require_video policy');
    native_enroll($vc,$student);
    $manifest=['course'=>$course,'course_url'=>get_permalink($course),'topics'=>$topics,'lessons'=>$lessons,
        'lesson_urls'=>array_map('get_permalink',$lessons),'markers'=>$markers,'student'=>$student,
        'other'=>$other,'quiz'=>$q,'quiz_course'=>$qc,'quiz_topic'=>$qt,'quiz_url'=>get_permalink($q),
        'ajax'=>admin_url('admin-ajax.php'),'rest'=>rest_url('tutor/v1/'),'nonce_name'=>tutor()->nonce,
        'video_lesson'=>$vl,'video_url'=>get_permalink($vl),'video_quiz_url'=>get_permalink($vq)];
    native_check(file_put_contents($file,wp_json_encode($manifest))!==false,'wrote fixture manifest');
    return;
}
$m=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
$c=$m['course'];$u=$m['student'];$other=$m['other'];
wp_set_current_user($u);
if (preg_match('/^open-([2-4])$/',$phase,$match)) {
    $rules=Plugin::config($c)['rules'];
    $rules[$m['topics'][(int)$match[1]-1]]=['mode'=>'open'];
    native_policy($c,$rules);
    return;
}
if (preg_match('/^check-([0-4])$/',$phase,$match)) {
    native_check((bool)EnrollmentModel::is_enrolled($c,$u),'Tutor recognizes learner enrollment in a fresh request');
    native_check((bool)EnrollmentModel::is_enrolled($c,$other),'Tutor recognizes second learner enrollment');
    native_check((bool)EnrollmentModel::is_enrolled($m['quiz_course'],$u),'Tutor recognizes quiz course enrollment');
    $n=(int)$match[1];$stats=tutor_utils()->get_course_completed_percent($c,$u,true);
    native_check((int)$stats['total_count']===4 && (int)$stats['completed_count']===$n
        && (int)$stats['completed_percent']===$n*25,'native progress '.($n*25).'%');
    foreach($m['lessons'] as $i=>$lesson)
        native_check((bool)tutor_utils()->is_completed_lesson($lesson,$u)===($i<$n),'native lesson record '.($i+1));
    native_check((int)tutor_utils()->get_course_completed_percent($c,$other)===0,'other learner progress isolated');
    native_check(Plugin::eligible($c,$u)===($n===4),'eligibility agrees with progress');
    native_check((bool)apply_filters('tlcd_course_completion_allowed',true,$c,$u)===($n===4),'certificate eligibility gate');
    $opts=(array)get_option('tutor_option',[]);
    update_option('tutor_option',array_replace($opts,['auto_course_complete_on_all_lesson_completion'=>true]));
    native_check(CourseModel::can_autocomplete_course($c,$u)===($n===4),'native auto-completion gate');
    update_option('tutor_option',$opts);
    native_check(!tutor_utils()->is_completed_course($c,$u,false),'no premature course completion');
    return;
}
if ($phase==='completed'||$phase==='relocked'){
    $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type='course_completed' AND comment_post_ID=%d AND user_id=%d",$c,$u));
    native_check($count===1,'one raw native completion preserved');
    native_check((bool)tutor_utils()->is_completed_course($c,$u,false)===($phase==='completed'),'effective course completion');
    return;
}
if ($phase==='relock'){
    $rules=Plugin::config($c)['rules'];$rules[$m['topics'][3]]=['mode'=>'manual'];
    native_policy($c,$rules);
    native_check((int)tutor_utils()->get_course_completed_percent($c,$u)===75,'relocked activity excluded from progress');
    native_check((bool)tutor_utils()->is_completed_lesson($m['lessons'][3],$u),'raw lesson record preserved');
    return;
}
if($phase==='relative'){
    $rules=Plugin::config($c)['rules'];$rules[$m['topics'][3]]=['mode'=>'enrollment','days'=>7];
    native_policy($c,$rules);
    $e=EnrollmentModel::is_enrolled($c,$u);
    $date=gmdate('Y-m-d H:i:s',time()-8*DAY_IN_SECONDS);
    native_check(false!==$wpdb->update($wpdb->posts,['post_date_gmt'=>$date,'post_date'=>$date],['ID'=>$e->ID]),'backdated disposable enrollment');
    clean_post_cache($e->ID);
    return;
}
if($phase==='relative-check'){
    native_check(Plugin::topicOpen($m['topics'][3],$u)&&!Plugin::topicOpen($m['topics'][3],$other),'enrollment-relative access differs between learners');
    return;
}
if($phase==='quiz-open'){
    native_policy($m['quiz_course'],[$m['quiz_topic']=>['mode'=>'open']]);
    return;
}
if($phase==='quiz-locked'||$phase==='quiz-started'){
    $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}tutor_quiz_attempts WHERE quiz_id=%d AND user_id=%d",$m['quiz'],$u));
    native_check(count($rows)===($phase==='quiz-locked'?0:1),'native quiz attempt count');
    if($phase==='quiz-started'){
        native_check($rows[0]->attempt_status==='attempt_started','native quiz attempt started');
        $state=Plugin::quizState($m['quiz'],$u);
        native_check(!$state['passed']&&!$state['submitted'],'started quiz does not pass at zero threshold');
    }
    native_check(!Plugin::eligible($m['quiz_course'],$u),'unsubmitted quiz cannot complete course');
    return;
}
if(preg_match('/^video-watched-(\d+)$/',$phase,$match)){
    // Stand in for minutes of heartbeats; the HTTP calls that follow add at most 10 s more.
    update_user_meta($u,'_tlcd_watch_'.$m['video_lesson'],['sec'=>(int)$match[1],'at'=>time()-10]);
    return;
}
if($phase==='video-recovery'){
    // Only disposable test data: simulate an older learner whose ended event was missed.
    delete_user_meta($u,'_tutor_completed_lesson_id_'.$m['video_lesson']);
    update_user_meta($u,'_tlcd_watch_'.$m['video_lesson'],['sec'=>240,'at'=>time()]);
    return;
}
if($phase==='video-skipped'||$phase==='video-completed'){
    native_check((bool)tutor_utils()->is_completed_lesson($m['video_lesson'],$u)===($phase==='video-completed'),
        'video lesson completes only after enough counted play time');
    return;
}
throw new RuntimeException('Unknown test phase');
