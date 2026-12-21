<?php
declare(strict_types=1);
namespace TutorLMS\ContentDrip;
defined('ABSPATH') || exit;

final class Admin {
    private static array $screens = [];
    public static function register(): void {
        add_action('admin_menu',[self::class,'menu'],90);
        add_action('admin_enqueue_scripts',[self::class,'assets']);
        add_action('admin_post_tlcd_save',[self::class,'save']);
    }
    public static function tr(string $en,string $th): string {
        return str_starts_with(get_user_locale(),'th') ? $th : $en;
    }
    public static function menu(): void {
        $title=self::tr('Content Drip','กำหนดการเปิดบทเรียน');
        self::$screens[]=add_submenu_page('tutor',$title,$title,'edit_posts','tlcd-content-drip',[self::class,'page']);
        // Retain the old Tools URL for existing links and course editors.
        self::$screens[]=add_management_page($title,$title,'edit_posts','tlcd',[self::class,'page']);
    }
    public static function assets(string $hook): void {
        if (!in_array($hook,self::$screens,true)) return;
        wp_enqueue_style('tlcd-admin',plugins_url('assets/admin.css',__FILE__),[],'0.1.4');
        wp_enqueue_script('tlcd-admin',plugins_url('assets/admin.js',__FILE__),[],'0.1.4',true);
    }
    public static function pageSlug(): string {
        return current_user_can('manage_tutor_instructor') ? 'tlcd-content-drip' : 'tlcd';
    }
    public static function pagePath(): string {
        return current_user_can('manage_tutor_instructor') ? 'admin.php' : 'tools.php';
    }
    /** Tutor curriculum owns all topic identities. New plans cannot create placeholders. */
    private static function normalizePlan(array $rows,array $curriculum,array $old,bool $reconcile=false) {
        if (count($rows)>1000) return new \WP_Error('tlcd_invalid_plan','Too many planned topics.');
        $titles=[];$seen=[];$normalized=[];
        foreach ($curriculum['topics'] as $topic) $titles[(int)$topic->ID]=$topic->post_title;
        foreach ($rows as $row) {
            if (!is_array($row)) return new \WP_Error('tlcd_invalid_plan','Invalid plan row.');
            $id=filter_var($row['topic_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $target=filter_var($row['expected_activities']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
            if ($id===false||$target===false||!isset($titles[$id])||isset($seen[$id])) {
                return new \WP_Error('tlcd_invalid_plan',self::tr('Choose an existing topic from Course Builder and a valid activity count. Duplicate topics are not allowed.','เลือกบทจริงที่สร้างใน Course Builder และจำนวนกิจกรรมที่ถูกต้อง โดยต้องไม่ซ้ำกัน'));
            }
            $seen[$id]=true;
            $normalized[]=['topic_id'=>$id,'title'=>$titles[$id],'expected_activities'=>max($target,$curriculum['counts'][$id]??0)];
        }
        $summary=Policy::summarizePlan($normalized,$curriculum['counts']);
        if ($summary['expected_topics']>1000||$summary['expected_activities']>100000)
            return new \WP_Error('tlcd_invalid_plan','Curriculum plan exceeds the supported limit.');
        // Do not silently lose an old reservation during migration or after a topic is removed.
        $previous=Policy::summarizePlan(is_array($old['plan']??null)?$old['plan']:[],$curriculum['counts']);
        $legacyDeficit=!isset($old['plan']) && !empty($old['enabled']) &&
            ($summary['expected_topics']<(int)($old['expected_topics']??0)||$summary['expected_activities']<(int)($old['expected_activities']??0));
        if (!$reconcile && ($previous['missing_topics']>0||$legacyDeficit)) {
            return new \WP_Error('tlcd_legacy_reserve',self::tr('Review the old reserved topics or totals and explicitly confirm the switch to the Course Builder curriculum.','ตรวจสอบบทหรือยอดสำรองเดิม แล้วกดยืนยันใช้เฉพาะหลักสูตรจริงจาก Course Builder ก่อนบันทึก'));
        }
        $plan=[];
        foreach ($summary['rows'] as $row) {
            $id=$row['topic_id'];
            $plan[]=['topic_id'=>$id,'title'=>$titles[$id],'expected_activities'=>$row['expected_activities']];
        }
        return ['plan'=>$plan,'expected_topics'=>$summary['expected_topics'],'expected_activities'=>$summary['expected_activities']];
    }

    public static function update(int $course,array $input) {
        if (get_post_type($course)!=='courses'||!current_user_can('edit_post',$course))
            return new \WP_Error('tlcd_forbidden','You cannot manage this course.');
        $curriculum=Plugin::curriculum($course);
        $topics=$curriculum['topics'];$old=Plugin::config($course);
        $cfg=['enabled'=>!empty($input['enabled']),'require_video'=>!empty($input['require_video']),'rules'=>[]];
        $explicitPlan=array_key_exists('plan',$input)||($input['plan_mode']??'')==='per_topic';
        if ($explicitPlan) {
            $rows=$input['plan']??[];
            if (!is_array($rows)) return new \WP_Error('tlcd_invalid_plan','Invalid curriculum plan.');
            $resolved=self::normalizePlan($rows,$curriculum,$old,!empty($input['reconcile_legacy']));
            if (is_wp_error($resolved)) return $resolved;
            $cfg=array_merge($cfg,$resolved);
        } elseif (is_array($old['plan']??null)) {
            // Old clients may update release rules without altering or losing any saved reservations.
            $summary=Policy::summarizePlan($old['plan'],$curriculum['counts']);
            foreach (['expected_topics','expected_activities'] as $key)
                if (isset($input[$key]) && (int)$input[$key]!== (int)($old[$key]??0) && (int)$input[$key]!== (int)$summary[$key])
                    return new \WP_Error('tlcd_plan_required','Use the real per-topic plan to change activity targets.');
            $cfg['plan']=$old['plan'];
            $cfg['expected_topics']=$summary['expected_topics'];
            $cfg['expected_activities']=$summary['expected_activities'];
        } elseif (!empty($old)) {
            // Preserve previously saved aggregate policy; reject new phantom totals.
            foreach (['expected_topics','expected_activities'] as $key) {
                if (isset($input[$key]) && (int)$input[$key]!== (int)($old[$key]??0))
                    return new \WP_Error('tlcd_plan_required','Use existing Course Builder topics to change the plan.');
                $cfg[$key]=(int)($old[$key]??0);
            }
        } else {
            $resolved=self::normalizePlan([],$curriculum,[]);
            if (is_wp_error($resolved)) return $resolved;
            foreach (['expected_topics','expected_activities'] as $key)
                if (isset($input[$key]) && (int)$input[$key]!== (int)$resolved[$key])
                    return new \WP_Error('tlcd_plan_required','Create topics in Course Builder and use the real per-topic plan.');
            $cfg=array_merge($cfg,$resolved);
        }
        if ($cfg['enabled']&&!$cfg['expected_topics']&&!$cfg['expected_activities']) return new \WP_Error('tlcd_invalid_plan','Set a planned topic or activity count.');
        foreach ($old['rules']??[] as $id=>$rule) {
            if (Plugin::topicCourse((int)$id)===$course) $cfg['rules'][(int)$id]=$rule;
        }
        foreach ($topics as $topic) {
            $id=(int)$topic->ID;$raw=$input['rules'][$id]??['mode'=>'manual'];
            if (!is_array($raw)||!in_array($raw['mode']??'',Policy::MODES,true)) return new \WP_Error('tlcd_invalid_rule','Invalid release mode.');
            $rule=['mode'=>$raw['mode'],'manual_open'=>!empty($raw['manual_open']),'release_at'=>0,'days'=>0];
            if ($rule['mode']==='scheduled') {
                $local=$raw['local_time']??'';
                $date=is_string($local)?\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$local,wp_timezone()):false;
                if (!$date||$date->format('Y-m-d\TH:i')!==$local) return new \WP_Error('tlcd_invalid_date','Invalid release date for topic '.$id);
                $rule['release_at']=$date->getTimestamp();
            }
            if ($rule['mode']==='enrollment') {
                $days=filter_var($raw['days']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]]);
                if ($days===false) return new \WP_Error('tlcd_invalid_days','Invalid enrollment delay.');
                $rule['days']=$days;
            }
            $cfg['rules'][$id]=$rule;
        }
        if (Plugin::config($course)!==$cfg&&update_post_meta($course,Plugin::META,$cfg)===false) return new \WP_Error('tlcd_save_failed','Could not save policy.');
        do_action('tlcd_policy_updated',$course,$cfg);
        clean_post_cache($course);
        return $cfg;
    }
    public static function page(): void {
        if (!current_user_can('edit_posts')) wp_die('Forbidden','',['response'=>403]);
        $course=isset($_GET['course_id'])&&is_scalar($_GET['course_id'])?absint($_GET['course_id']):0;
        $courses=get_posts(['post_type'=>'courses','post_status'=>['publish','draft','private','pending'],'numberposts'=>-1,'orderby'=>'title','order'=>'ASC']);
        $courses=array_values(array_filter($courses,static fn($p)=>current_user_can('edit_post',$p->ID)));
        if (!$course && count($courses)===1) $course=(int)$courses[0]->ID;
        $valid=$course && get_post_type($course)==='courses' && current_user_can('edit_post',$course);
        $cfg=$valid?Plugin::config($course):[];
        $topics=$valid?Plugin::topics($course):[];
        $items=$valid?(tutor_utils()->get_course_contents_by_id($course)?:[]):[];
        $counts=array_fill_keys(array_map(static fn($t)=>(int)$t->ID,$topics),0);
        foreach ($items as $item) {
            $parent=(int)$item->post_parent;
            if (isset($counts[$parent])) $counts[$parent]++;
        }
        $actual=array_sum($counts);
        $enabled=!empty($cfg['enabled']);
        $legacyTopics=(int)($cfg['expected_topics']??0);
        $legacyActivities=(int)($cfg['expected_activities']??0);
        $planSummary=$valid?Plugin::planSummary($course):['rows'=>[],'expected_topics'=>0,'expected_activities'=>0,'missing_topics'=>0];
        $planRows=array_values(array_filter($planSummary['rows'],static fn($r)=>$r['published']));
        $plannedTopics=count($planRows);
        $plannedActivities=array_sum(array_column($planRows,'expected_activities'));
        $missingTopics=(int)$planSummary['missing_topics'];
        $legacy=$missingTopics>0||(!isset($cfg['plan'])&&$enabled&&($plannedTopics<$legacyTopics||$plannedActivities<$legacyActivities));
        $builderUrl=add_query_arg(['page'=>'create-course','course_id'=>$course],admin_url('admin.php')).'#/curriculum';
        $now=time();
        $labels=[
            'open'=>self::tr('Open','เปิดแล้ว'),
            'locked'=>self::tr('Locked','ยังไม่เปิด'),
            'scheduled'=>self::tr('Scheduled','รอตามกำหนด'),
            'relative'=>self::tr('Per learner','ตามวันลงทะเบียน'),
            'inactive'=>self::tr('Not enforced','ยังไม่บังคับใช้'),
        ];
        require __DIR__.'/views/admin.php';
    }
    public static function save(): void {
        $course=isset($_POST['course_id'])&&is_scalar($_POST['course_id'])?absint($_POST['course_id']):0;
        check_admin_referer('tlcd_save_'.$course);
        $result=self::update($course,isset($_POST['policy'])&&is_array($_POST['policy'])?wp_unslash($_POST['policy']):[]);
        if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()),'',['response'=>400,'back_link'=>true]);
        wp_safe_redirect(add_query_arg(['page'=>self::pageSlug(),'course_id'=>$course,'saved'=>1],admin_url(self::pagePath())));exit;
    }
}
