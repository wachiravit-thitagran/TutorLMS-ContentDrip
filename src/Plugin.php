<?php
declare(strict_types=1);
namespace TutorLMS\ContentDrip;
use Tutor\Models\EnrollmentModel;
defined('ABSPATH') || exit;

final class Plugin {
    public const META = '_tlcd_policy';
    public const DOMAIN = 'tutor-lms-content-drip';
    public const TYPES = ['lesson','tutor_quiz','tutor_assignments'];

    public static function register(): void {
        add_filter('tutor_course_content_access',[self::class,'access'],PHP_INT_MAX,2);
        add_filter('tutor_course/single/content/show_permalink',[self::class,'permalink'],PHP_INT_MAX,2);
        add_filter('tutor_course/contents/lesson/title',[self::class,'lockedTitle'],20,2);
        add_filter('the_title',[self::class,'topicTitle'],20,2);
        add_filter('tutor_validate_lesson_complete',[self::class,'lessonComplete'],PHP_INT_MAX,3);
        add_action('tutor_quiz/start/before',[self::class,'quizStart'],1,2);
        add_action('tutor_quiz_before_finish',[self::class,'quizFinish'],1,3);
        add_action('tutor_quiz/attempt_ended',[self::class,'surveySubmitted'],5,2);
        add_action('template_redirect',[self::class,'guardPage'],0);
        foreach (['tutor_render_lesson_content','tutor_render_quiz_content','tutor_quiz_timeout','tutor_quiz_abandon','tutor_quiz_check_answer','tutor_load_lesson_comments','tutor_single_course_lesson_load_more','tutor_create_lesson_comment','tutor_delete_lesson_comment','tutor_update_lesson_comment','tutor_reply_lesson_comment'] as $action) {
            add_action('wp_ajax_'.$action,[self::class,'guardAjax'],0);
            add_action('wp_ajax_nopriv_'.$action,[self::class,'guardAjax'],0);
        }
        add_filter('tutor_course_completed_percent',[self::class,'progressFilter'],PHP_INT_MAX,4);
        add_filter('tutor_user_can_complete_course',[self::class,'completionFilter'],PHP_INT_MAX,3);
        add_filter('is_completed_course',[self::class,'completedFilter'],PHP_INT_MAX,3);
        add_action('tutor_course_complete_before',[self::class,'beforeComplete'],0,1);
        add_filter('rest_endpoints',[self::class,'restEndpoints'],100);
        foreach (array_merge(['topics'],self::TYPES) as $type)
            add_filter('rest_prepare_'.$type,[self::class,'redactRest'],PHP_INT_MAX,3);
        add_action('template_redirect',[self::class,'noCache'],1);
        add_action('wp_footer',[self::class,'videoFooter']);
        add_action('wp_ajax_tlcd_watch_beat',[self::class,'watchBeat']);
        add_action('wp_ajax_sync_video_playback',[self::class,'videoSync'],1);
        add_filter('tlcd_course_completion_allowed',static fn($ok,$course,$user)=>$ok && self::eligible((int)$course,(int)$user),10,3);
    }
    public static function config(int $course): array {
        $value=get_post_meta($course,self::META,true);
        return is_array($value)?$value:[];
    }
    public static function enabled(int $course): bool {
        return !empty(self::config($course)['enabled']);
    }
    public static function topics(int $course): array {
        return get_posts(['post_type'=>'topics','post_parent'=>$course,'post_status'=>'publish',
            'numberposts'=>-1,'orderby'=>['menu_order'=>'ASC','ID'=>'ASC'],'suppress_filters'=>true]);
    }
    public static function topicCourse(int $topic): int {
        if (!$topic) return 0;
        $post=get_post($topic);
        return $post && $post->post_type==='topics' && get_post_type($post->post_parent)==='courses'?(int)$post->post_parent:0;
    }
    public static function itemTopic(int $item): int {
        if (!$item) return 0;
        $post=get_post($item);
        if (!$post) return 0;
        if ($post->post_type==='topics') return self::topicCourse($item)?$item:0;
        return in_array($post->post_type,self::TYPES,true)&&self::topicCourse((int)$post->post_parent)?(int)$post->post_parent:0;
    }
    public static function editor(int $course,int $user): bool {
        return $user>0 && user_can($user,'edit_post',$course);
    }
    public static function enrollmentTime(int $course,int $user): ?int {
        if (!$user) return null;
        $e=EnrollmentModel::is_enrolled($course,$user);
        if (!$e||empty($e->post_date_gmt)) return null;
        $at=strtotime($e->post_date_gmt.' UTC');
        return $at!==false&&$at>0?$at:null;
    }
    /**
     * Single access decision for a topic or any of its learning activities.
     * Preview may bypass a release restriction, but completion/progress never do.
     */
    public static function decision(int $item,int $user,bool $editorBypass=true,?int $now=null): array {
        $topic=self::itemTopic($item);
        $course=self::topicCourse($topic);
        $cfg=$course?self::config($course):[];
        $base=['course_id'=>$course,'topic_id'=>$topic,'released'=>true,'mode'=>'unmanaged','release_at'=>null,'locked'=>false];
        if (!$course||empty($cfg['enabled'])) return $base;
        $rule=$cfg['rules'][$topic]??['mode'=>'manual'];
        if (!is_array($rule)) $rule=['mode'=>'invalid'];
        $enrolled=($rule['mode']??'')==='enrollment'?self::enrollmentTime($course,$user):null;
        $state=Policy::releaseStatus($rule,$now??time(),$enrolled);
        $state['locked']=!$state['released']&&!($editorBypass&&self::editor($course,$user));
        return array_replace($base,$state);
    }
    public static function topicOpen(int $topic,int $user,?int $now=null): bool {
        return self::decision($topic,$user,false,$now)['released'];
    }
    public static function locked(int $item,int $user,bool $editorBypass=true): bool {
        return self::decision($item,$user,$editorBypass)['locked'];
    }
    private static function text(string $en,string $th): string {
        return str_starts_with(determine_locale(),'th')?$th:$en;
    }
    public static function message(): string {
        return self::text(__('This topic has not been released yet.',self::DOMAIN),'บทเรียนนี้ยังไม่เปิดให้เรียน');
    }
    private static function dateLabel(int $at): string {
        return wp_date(get_option('date_format').' '.get_option('time_format'),$at);
    }
    /** Shared UI payload; no access check or release calculation in the view. */
    public static function denialView(array $decision): array {
        $course=(int)($decision['course_id']??0);
        $at=$decision['release_at']??null;
        $description=$at!==null
            ?sprintf(self::text(__('Opens on %s',self::DOMAIN),'กำหนดเปิดเรียน: %s'),self::dateLabel((int)$at))
            :self::text(__('Please return to the course to check available lessons.',self::DOMAIN),'กรุณากลับไปที่หน้าคอร์สเพื่อตรวจสอบบทเรียนที่เปิดให้เรียนแล้ว');
        $url=$course&&get_post_status($course)==='publish'?get_permalink($course):false;
        return [
            'headline'=>self::text(__('Content locked',self::DOMAIN),'บทเรียนยังไม่เปิด'),
            'message'=>self::message(),
            'description'=>$description,
            'button'=>['url'=>$url?:home_url('/'),'text'=>$url?self::text(__('Back to course',self::DOMAIN),'กลับไปหน้าคอร์ส'):self::text(__('Home',self::DOMAIN),'กลับหน้าแรก')],
        ];
    }
    public static function denied(): \WP_Error {
        return new \WP_Error('tlcd_locked',self::message(),['status'=>403]);
    }
    public static function access($ok,array $args): bool {
        return (bool)$ok&&!self::locked((int)($args['current_post_id']??0),get_current_user_id());
    }
    public static function permalink($ok,$item) {
        return self::locked((int)$item,get_current_user_id())?false:$ok;
    }
    public static function lockedTitle($title,$item) {
        return self::locked((int)$item,get_current_user_id())?esc_html(get_post_field('post_title',(int)$item)).' — '.esc_html(self::text(__('Locked',self::DOMAIN),'ยังไม่เปิด')):$title;
    }
    public static function topicTitle($title,$id) {
        if (is_admin()||get_post_type((int)$id)!=='topics') return $title;
        $decision=self::decision((int)$id,get_current_user_id());
        if (!$decision['locked']) return $title;
        $label=$decision['release_at']!==null
            ?sprintf(self::text(__('Opens %s',self::DOMAIN),'เปิด %s'),self::dateLabel($decision['release_at']))
            :self::text(__('Locked',self::DOMAIN),'ยังไม่เปิด');
        return $title.' — '.$label;
    }
    public static function lessonComplete($ok,$user,$item): bool {
        if (!$ok||self::locked((int)$item,(int)$user,false)) return false;
        return !self::requiresVideo((int)$item)||!self::hasVideo((int)$item)||self::watchQualified((int)$item,(int)$user);
    }
    public static function requiresVideo(int $item): bool {
        $course=self::topicCourse(self::itemTopic($item));
        $cfg=$course?self::config($course):[];
        return !empty($cfg['enabled'])&&!empty($cfg['require_video']);
    }
    /** Same rule Tutor uses: a lesson has a video unless its source is empty or '-1'. */
    public static function hasVideo(int $lesson): bool {
        $video=tutor_utils()->get_video($lesson);
        return is_array($video)&&!empty($video['source'])&&$video['source']!=='-1';
    }
    /** Video lesson the learner must finish before this quiz opens, or 0. */
    public static function videoBlocker(int $quiz,int $user,bool $editorBypass=true): int {
        if (get_post_type($quiz)!=='tutor_quiz'||!self::requiresVideo($quiz)) return 0;
        $course=self::topicCourse(self::itemTopic($quiz));
        if ($editorBypass&&self::editor($course,$user)) return 0;
        $items=[];
        foreach (tutor_utils()->get_course_contents_by_topic(self::itemTopic($quiz),-1)->posts as $post) {
            $lesson=$post->post_type==='lesson';
            $id=(int)$post->ID;
            $video=$lesson&&self::hasVideo($id);
            // Recover previously earned watch time on the learner's next quiz visit.
            if ($video&&$user===get_current_user_id()) self::completeWatched($id,$user);
            $items[]=['id'=>$id,'type'=>$post->post_type,'video'=>$video,
                'completed'=>$lesson&&$user&&tutor_utils()->is_completed_lesson($id,$user)];
            if ($id===$quiz) break;
        }
        return Policy::videoGate($items,$quiz);
    }
    private static function sendToVideo(int $lesson): void {
        nocache_headers();
        wp_safe_redirect(add_query_arg('tlcd_watch','1',get_permalink($lesson)));
        exit;
    }
    public static function videoFooter(): void {
        if (!is_singular('lesson')) return;
        if (!empty($_GET['tlcd_watch']))
            echo '<div role="alert" class="tlcd-video-notice" style="position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:99999;max-width:90vw;padding:12px 20px;border-radius:8px;background:#fff4e5;color:#663c00;border:1px solid #f5c26b;box-shadow:0 4px 16px rgba(0,0,0,.15)">'
                .esc_html(self::text(__('Watch at least 80% of the lesson video before taking the quiz.',self::DOMAIN),'กรุณารับชมวิดีโออย่างน้อย 80% ก่อนทำแบบทดสอบ')).'</div>';
        $lesson=(int)get_queried_object_id();
        if (!is_user_logged_in()||!self::requiresVideo($lesson)||!self::hasVideo($lesson)) return;
        // Heartbeat while Tutor's player (window.TutorLessonPlayer, a Plyr instance) is playing in a visible tab.
        $data=wp_json_encode(['url'=>admin_url('admin-ajax.php'),'body'=>['action'=>'tlcd_watch_beat','lesson_id'=>$lesson,'nonce'=>wp_create_nonce('tlcd_watch')],'every'=>Policy::BEAT*1000],JSON_HEX_TAG);
        echo '<script>(function(c){setInterval(function(){var p=window.TutorLessonPlayer;'
            .'if(p&&p.playing&&!document.hidden)fetch(c.url,{method:"POST",credentials:"same-origin",body:new URLSearchParams(c.body)});},c.every);})('.$data.');</script>';
    }
    /** Heartbeat from our footer script. Completion depends only on accumulated server time. */
    public static function watchBeat(): void {
        if (!check_ajax_referer('tlcd_watch','nonce',false)) wp_send_json_error(null,403);
        $lesson=self::inputId('lesson_id');
        $user=get_current_user_id();
        $sec=self::recordWatch($lesson);
        if ($sec===null) wp_send_json_error(null,403);
        self::completeWatched($lesson,$user);
        wp_send_json_success(['completed'=>(bool)tutor_utils()->is_completed_lesson($lesson,$user)]);
    }
    /** Preserve Tutor's position sync, but do not let a player event decide completion. */
    public static function videoSync(): void {
        if (!tutor_utils()->is_nonce_verified('post')) return;
        $lesson=self::inputId('post_id');
        if (!$lesson||!self::requiresVideo($lesson)||!self::hasVideo($lesson)) return;
        unset($_POST['is_ended'],$_REQUEST['is_ended']);
        if (self::recordWatch($lesson)!==null) self::completeWatched($lesson,get_current_user_id());
    }
    /** The administrator's stored video runtime is authoritative; never trust a client duration. */
    private static function watchDuration(int $lesson): float {
        $video=(array)tutor_utils()->get_video($lesson);
        $r=is_array($video['runtime']??null)?$video['runtime']:[];
        $saved=absint($r['hours']??0)*HOUR_IN_SECONDS+absint($r['minutes']??0)*MINUTE_IN_SECONDS+absint($r['seconds']??0);
        return (float)($saved?:absint($video['duration_sec']??0));
    }
    private static function watchAccess(int $lesson,int $user): bool {
        return $user>0&&$user===get_current_user_id()&&get_post_type($lesson)==='lesson'
            &&get_post_status($lesson)==='publish'&&self::requiresVideo($lesson)&&self::hasVideo($lesson)
            &&!self::locked($lesson,$user,false)&&tutor_utils()->has_enrolled_content_access('lesson',$lesson,$user);
    }
    private static function watchQualified(int $lesson,int $user): bool {
        if (!self::watchAccess($lesson,$user)) return false;
        $state=(array)get_user_meta($user,'_tlcd_watch_'.$lesson,true);
        return Policy::watchedEnough((int)($state['sec']??0),self::watchDuration($lesson));
    }
    /** Reconcile only the current learner, without changing any existing completion or quiz record. */
    private static function completeWatched(int $lesson,int $user): void {
        if (!self::watchQualified($lesson,$user)||tutor_utils()->is_completed_lesson($lesson,$user)) return;
        \Tutor\Models\LessonModel::mark_lesson_complete($lesson,$user);
    }
    /** Seconds of play counted for the current learner, or null when the gate does not apply. */
    private static function recordWatch(int $lesson): ?int {
        $user=get_current_user_id();
        if (!self::watchAccess($lesson,$user)) return null;
        $key='_tlcd_watch_'.$lesson;
        $state=Policy::watchBeat((array)get_user_meta($user,$key,true),time());
        update_user_meta($user,$key,$state);
        return $state['sec'];
    }
    private static function denyPage(array $decision): void {
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        nocache_headers();
        status_header(403);
        $view=self::denialView($decision);
        // The native Tutor permission view inherits the site's theme, navigation
        // and dark mode. Only render it once WordPress is in the front-end template phase.
        if (doing_action('template_redirect')&&function_exists('tutor_load_template')) {
            tutor_load_template('permission-denied',$view);
            exit;
        }
        wp_die(esc_html($view['message']).'<p>'.esc_html($view['description']).'</p>',esc_html($view['headline']),['response'=>403,'back_link'=>true]);
    }
    public static function quizStart($quiz,$user): void {
        $decision=self::decision((int)$quiz,(int)$user,false);
        if ($decision['locked']) self::denyPage($decision);
        $lesson=self::videoBlocker((int)$quiz,(int)$user,false);
        if ($lesson) self::sendToVideo($lesson);
    }
    public static function quizFinish($attempt,$quiz,$user): void {self::quizStart($quiz,$user);}
    /**
     * A quiz with a 0% passing grade has nothing to grade, so its open-ended answers (e.g. a course
     * survey) must not hold the learner in "review required". Accept them in full on submission.
     */
    public static function surveySubmitted($attemptId,$course): void {
        global $wpdb;
        $attempt=tutor_utils()->get_attempt((int)$attemptId);
        if (!is_object($attempt)||$attempt->attempt_status!=='review_required'||!self::enabled((int)$course)) return;
        $grade=tutor_utils()->get_quiz_option((int)$attempt->quiz_id,'passing_grade',null);
        if (!is_numeric($grade)||(float)$grade!==0.0) return;
        $answers=$wpdb->prefix.'tutor_quiz_attempt_answers';
        $wpdb->query($wpdb->prepare("UPDATE $answers SET is_correct=1, achieved_mark=question_mark WHERE quiz_attempt_id=%d AND is_correct IS NULL",$attempt->attempt_id));
        $earned=(float)$wpdb->get_var($wpdb->prepare("SELECT SUM(achieved_mark) FROM $answers WHERE quiz_attempt_id=%d",$attempt->attempt_id));
        $wpdb->update($wpdb->prefix.'tutor_quiz_attempts',['attempt_status'=>'attempt_ended','earned_marks'=>$earned],['attempt_id'=>$attempt->attempt_id]);
        \Tutor\Models\QuizModel::update_attempt_result($attempt->attempt_id);
    }
    private static function inputId(string $key): int {
        return isset($_POST[$key])&&is_scalar($_POST[$key])?absint($_POST[$key]):0;
    }
    private static function attemptQuiz(int $id,int $user): int {
        if (!$id||!$user) return 0;
        $a=tutor_utils()->get_attempt($id);
        return is_object($a)&&(int)$a->user_id===$user?(int)$a->quiz_id:0;
    }
    private static function inputItems(int $user): array {
        return [self::inputId('lesson_id'),self::inputId('quiz_id'),self::inputId('post_id'),self::attemptQuiz(self::inputId('attempt_id'),$user)];
    }
    public static function guardPage(): void {
        $user=get_current_user_id();
        if (is_singular(array_merge(['topics'],self::TYPES))) {
            $decision=self::decision((int)get_queried_object_id(),$user);
            if ($decision['locked']) self::denyPage($decision);
            if (is_singular('lesson')) self::completeWatched((int)get_queried_object_id(),$user);
            $lesson=self::videoBlocker((int)get_queried_object_id(),$user);
            if ($lesson) self::sendToVideo($lesson);
        }
        $a=isset($_POST['tutor_action'])&&is_string($_POST['tutor_action'])?sanitize_key(wp_unslash($_POST['tutor_action'])):'';
        if (in_array($a,['tutor_start_quiz','tutor_finish_quiz_attempt','tutor_answering_quiz_question','tutor_complete_lesson'],true))
            foreach (self::inputItems($user) as $id) {
                if (!$id) continue;
                $decision=self::decision($id,$user,false);
                if ($decision['locked']) self::denyPage($decision);
                $lesson=self::videoBlocker($id,$user,false);
                if ($lesson) self::sendToVideo($lesson);
            }
    }
    public static function guardAjax(): void {
        $user=get_current_user_id();
        foreach (self::inputItems($user) as $id) if ($id&&self::locked($id,$user)) {
            nocache_headers();
            wp_send_json_error(['message'=>self::message(),'code'=>'tlcd_locked'],403);
        }
        foreach (self::inputItems($user) as $id) if ($id&&self::videoBlocker($id,$user)) {
            nocache_headers();
            wp_send_json_error(['message'=>self::text(__('Watch at least 80% of the lesson video before taking the quiz.',self::DOMAIN),'กรุณารับชมวิดีโออย่างน้อย 80% ก่อนทำแบบทดสอบ'),'code'=>'tlcd_watch_video'],403);
        }
    }
    public static function noCache(): void {
        $id=(int)get_queried_object_id();
        if (!$id) return;
        $course=get_post_type($id)==='courses'?$id:self::topicCourse(self::itemTopic($id));
        if ($course&&self::enabled($course)) {
            if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
            nocache_headers();
        }
    }
    /** Published curriculum counts used by the plan editor and its API. */
    public static function curriculum(int $course): array {
        $topics=self::topics($course);
        $counts=array_fill_keys(array_map(static fn($t)=>(int)$t->ID,$topics),0);
        foreach (tutor_utils()->get_course_contents_by_id($course)?:[] as $item) {
            $id=(int)$item->post_parent;
            if (isset($counts[$id])) $counts[$id]++;
        }
        return ['topics'=>$topics,'counts'=>$counts];
    }
    public static function planSummary(int $course): array {
        $cfg=self::config($course);
        $c=self::curriculum($course);
        $summary=Policy::summarizePlan(is_array($cfg['plan']??null)?$cfg['plan']:[],$c['counts']);
        $titles=[];
        foreach ($c['topics'] as $t) $titles[(int)$t->ID]=$t->post_title;
        foreach ($summary['rows'] as &$row) if ($row['published']) $row['title']=$titles[$row['topic_id']];
        unset($row);
        $summary['mode']=array_key_exists('plan',$cfg)?'per_topic':'legacy';
        if ($summary['mode']==='legacy') {
            $summary['legacy_expected_topics']=(int)($cfg['expected_topics']??0);
            $summary['legacy_expected_activities']=(int)($cfg['expected_activities']??0);
        }
        return $summary;
    }

    /** Shared quiz state for the theme, progress and completion eligibility. */
    public static function quizState(int $quiz,int $user): array {
        $course=self::topicCourse(self::itemTopic($quiz));
        if (!$course||get_post_type($quiz)!=='tutor_quiz'||!$user) return Quiz_State::evaluate([],0);
        return self::quizStates($course,$user,[$quiz])[$quiz];
    }
    private static function quizStates(int $course,int $user,array $quizzes): array {
        global $wpdb;
        $quizzes=array_values(array_unique(array_map('intval',$quizzes)));
        if (!$quizzes) return [];
        $marks=implode(',',array_fill(0,count($quizzes),'%d'));
        $args=array_merge([$course,$user],$quizzes);
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT quiz_id,attempt_status,result,total_marks,earned_marks,total_answered_questions,attempt_ended_at
             FROM {$wpdb->prefix}tutor_quiz_attempts WHERE course_id=%d AND user_id=%d AND quiz_id IN ($marks)",...$args),ARRAY_A);
        $available=is_array($rows)&&!$wpdb->last_error;
        $groups=[];
        if ($available) foreach ($rows as $row) $groups[(int)$row['quiz_id']][]=$row;
        $states=[];
        foreach ($quizzes as $quiz) {
            $states[$quiz]=Quiz_State::evaluate($groups[$quiz]??[],(float)tutor_utils()->get_quiz_option($quiz,'passing_grade',0));
            $states[$quiz]['available']=$available;
        }
        return $states;
    }
    /** Count confirmed submissions in progress; strict eligibility requires passes. */
    public static function stats(int $course,int $user,bool $requirePassedQuizzes=false): array {
        $cfg=self::config($course);
        $topics=self::topics($course);
        $items=tutor_utils()->get_course_contents_by_id($course)?:[];
        $locked=[];$published=[];
        foreach ($topics as $topic) {
            $published[(int)$topic->ID]=true;
            if (!self::topicOpen((int)$topic->ID,$user)) $locked[(int)$topic->ID]=true;
        }
        $nonempty=[];$actual=0;$completed=0;$quizzes=[];
        $counts=array_fill_keys(array_keys($published),0);
        foreach ($items as $item) {
            $topic=(int)$item->post_parent;
            if (!isset($published[$topic])) continue;
            $actual++;$nonempty[$topic]=true;$counts[$topic]++;
            if (isset($locked[$topic])||!$user) continue;
            if ($item->post_type==='lesson'&&tutor_utils()->is_completed_lesson($item->ID,$user)) $completed++;
            elseif ($item->post_type==='tutor_quiz') $quizzes[]=(int)$item->ID;
            elseif ($item->post_type==='tutor_assignments'&&tutor_utils()->is_assignment_submitted($item->ID,$user)) $completed++;
        }
        foreach (self::quizStates($course,$user,$quizzes) as $state) {
            if ($state['available']&&($requirePassedQuizzes?$state['passed']:$state['submitted'])) $completed++;
        }
        if (is_array($cfg['plan']??null)) {
            $summary=Policy::summarizePlan($cfg['plan'],$counts);
            return Policy::progress($actual,$completed,count($nonempty),$summary['expected_topics'],$summary['expected_activities'],!empty($locked));
        }
        return Policy::progress($actual,$completed,count($nonempty),max(count($topics),(int)($cfg['expected_topics']??0)),(int)($cfg['expected_activities']??0),!empty($locked));
    }
    public static function progressFilter($result,$course,$user,$getStats) {
        if (!self::enabled((int)$course)) return $result;
        $s=self::stats((int)$course,(int)$user);
        return $getStats?$s:$s['completed_percent'];
    }
    public static function eligible(int $course,int $user): bool {
        if (!self::enabled($course)) return true;
        if (!$user) return false;
        $strict=tutor_utils()->get_option('course_completion_process')==='strict';
        $s=self::stats($course,$user,$strict);
        return $s['total_count']>0&&$s['completed_count']===$s['total_count'];
    }
    public static function completionFilter($ok,$user,$course) {
        if (is_wp_error($ok)||!$ok) return $ok;
        return self::eligible((int)$course,(int)$user)?$ok:new \WP_Error('tlcd_incomplete',__('Complete every planned topic before completing this course.',self::DOMAIN));
    }
    public static function completedFilter($completed,$course,$user) {
        return $completed&&!self::eligible((int)$course,(int)$user)?false:$completed;
    }
    /** Core before hook has no target learner ID, so use only for current learner requests. */
    public static function beforeComplete($course): void {
        $user=get_current_user_id();
        if ($user&&!self::editor((int)$course,$user)&&!self::eligible((int)$course,$user)) {
            nocache_headers();
            wp_die(esc_html(self::text(__('Complete every planned topic before completing this course.',self::DOMAIN),'กรุณาเรียนทุกบทให้ครบก่อนจบคอร์ส')),esc_html(self::text(__('Course not complete',self::DOMAIN),'ยังเรียนไม่ครบหลักสูตร')),['response'=>403,'back_link'=>true]);
        }
    }
    private static function anyLocked(int $course,int $user): bool {
        if (!self::enabled($course)||self::editor($course,$user)) return false;
        foreach (self::topics($course) as $topic) if (!self::topicOpen((int)$topic->ID,$user)) return true;
        return false;
    }
    /** Known Tutor v4.2.1 content endpoints: guard after original permission checks. */
    public static function restEndpoints(array $routes): array {
        foreach ($routes as $route=>&$handlers) {
            if (!preg_match('~^/tutor/v1/(?:lessons|quizzes|quiz-question-answer|quiz-attempt-details|topics|course-contents)(?:/|$)~',$route)) continue;
            foreach ($handlers as &$handler) {
                if (!is_array($handler)||!isset($handler['callback'])||!is_callable($handler['callback'])) continue;
                $original=$handler['callback'];
                $handler['callback']=static function ($request) use ($original) {
                    $path=$request->get_route();$user=get_current_user_id();
                    $id=absint($request->get_param('id'));$topic=absint($request->get_param('topic_id'));
                    if (preg_match('~/(?:topics|course-contents)(?:/|$)~',$path)) {
                        if (self::anyLocked($id?:absint($request->get_param('course_id')),$user)) return self::denied();
                    } elseif (($topic&&self::locked($topic,$user))||($id&&self::locked($id,$user))) return self::denied();
                    elseif ($id&&self::videoBlocker($id,$user,false)) return new \WP_Error('tlcd_watch_video',self::text(__('Watch at least 80% of the lesson video before taking the quiz.',self::DOMAIN),'กรุณารับชมวิดีโออย่างน้อย 80% ก่อนทำแบบทดสอบ'),['status'=>403]);
                    return call_user_func($original,$request);
                };
            }
            unset($handler);
        }
        unset($handlers);
        return $routes;
    }
    public static function redactRest($response,$post,$request) {
        if (is_object($post)&&self::locked((int)$post->ID,get_current_user_id())&&$response instanceof \WP_REST_Response)
            $response->set_data(['id'=>(int)$post->ID,'title'=>['rendered'=>esc_html($post->post_title)],'locked'=>true]);
        return $response;
    }
}
