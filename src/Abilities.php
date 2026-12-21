<?php
declare(strict_types=1);
namespace TutorLMS\ContentDrip;
defined('ABSPATH') || exit;

final class Abilities {
    public static function register(): void {
        add_action('wp_abilities_api_categories_init',static function () {
            if (function_exists('wp_register_ability_category')) wp_register_ability_category('tutorlms-content-drip',['label'=>'Tutor LMS Content Drip','description'=>'Manage topic release policies.']);
        });
        add_action('wp_abilities_api_init',[self::class,'init']);
    }
    public static function permitted(array $input): bool {
        $course=(int)($input['course_id']??0);
        return get_post_type($course)==='courses'&&current_user_can('edit_post',$course);
    }
    public static function canInspectQuiz(array $input): bool {
        return is_user_logged_in()&&current_user_can('manage_options')&&self::permitted($input);
    }
    public static function inspectQuiz(array $input) {
        if (!self::canInspectQuiz($input)) return new \WP_Error('tlcd_forbidden','Quiz inspection requires a course administrator.');
        $course=(int)($input['course_id']??0);$quiz=(int)($input['quiz_id']??0);$user=(int)($input['user_id']??0);
        if (!get_userdata($user)||get_post_type($quiz)!=='tutor_quiz'||Plugin::topicCourse(Plugin::itemTopic($quiz))!==$course)
            return new \WP_Error('tlcd_invalid_quiz_scope','Quiz or learner does not match the requested course scope.');
        return ['course_id'=>$course,'quiz_id'=>$quiz,'user_id'=>$user,'assessment'=>Plugin::quizState($quiz,$user),
            'passing_grade'=>(float)tutor_utils()->get_quiz_option($quiz,'passing_grade',0),
            'release'=>Plugin::decision($quiz,$user,false),'course_progress'=>Plugin::stats($course,$user),
            'completion_policy_allows'=>Plugin::eligible($course,$user)];
    }
    public static function init(): void {
        if (!function_exists('wp_register_ability')) return;
        $schema=['type'=>'object','properties'=>['course_id'=>['type'=>'integer','minimum'=>1]],'required'=>['course_id'],'additionalProperties'=>false];
        wp_register_ability('tutorlms-content-drip/get-policy',[
            'label'=>'Get Content Drip Policy','description'=>'Read the curriculum and release policy.','category'=>'tutorlms-content-drip','input_schema'=>$schema,
            'output_schema'=>['type'=>'object','additionalProperties'=>true],'permission_callback'=>[self::class,'permitted'],
            'execute_callback'=>static function(array $input):array {
                $id=(int)$input['course_id'];$curriculum=Plugin::curriculum($id);
                return ['course_id'=>$id,'policy'=>Plugin::config($id),'topics'=>array_map(static fn($p)=>['id'=>(int)$p->ID,'title'=>$p->post_title,'actual_activities'=>$curriculum['counts'][(int)$p->ID]],$curriculum['topics']),'plan_summary'=>Plugin::planSummary($id)];
            },
            'meta'=>['show_in_rest'=>true,'mcp'=>['public'=>true,'type'=>'tool'],'annotations'=>['readonly'=>true,'destructive'=>false,'idempotent'=>true]],
        ]);
        wp_register_ability('tutorlms-content-drip/get-learner-quiz-state',[
            'label'=>'Inspect effective quiz state','description'=>'Read the shared submission and passing decision for one course, quiz and learner. Distinguishes an unfinished 0% pre-test from a submitted zero score. No writes.',
            'category'=>'tutorlms-content-drip',
            'input_schema'=>['type'=>'object','properties'=>['course_id'=>['type'=>'integer','minimum'=>1],'quiz_id'=>['type'=>'integer','minimum'=>1],'user_id'=>['type'=>'integer','minimum'=>1]],'required'=>['course_id','quiz_id','user_id'],'additionalProperties'=>false],
            'output_schema'=>['type'=>'object','additionalProperties'=>true],'permission_callback'=>[self::class,'canInspectQuiz'],'execute_callback'=>[self::class,'inspectQuiz'],
            'meta'=>['mcp'=>['public'=>true,'type'=>'tool'],'annotations'=>['readonly'=>true,'destructive'=>false,'idempotent'=>true]],
        ]);
        $schema['properties']['policy']=['type'=>'object','properties'=>[
            'enabled'=>['type'=>'boolean'],'require_video'=>['type'=>'boolean','description'=>'Keep a quiz closed until the learner finishes every earlier video lesson in its topic.'],'expected_topics'=>['type'=>'integer','minimum'=>0,'maximum'=>1000],
            'expected_activities'=>['type'=>'integer','minimum'=>0,'maximum'=>100000],
            'reconcile_legacy'=>['type'=>'boolean','description'=>'Explicitly confirm replacing obsolete reserved topics or aggregate targets with the real curriculum. May increase progress.'],
            'plan'=>['type'=>'array','maxItems'=>1000,'description'=>'Activity targets for actual published Tutor LMS topics only. Create topics in Course Builder; existing topics not included are counted automatically. Totals are derived.','items'=>[
                'type'=>'object','properties'=>['topic_id'=>['type'=>'integer','minimum'=>1],'title'=>['type'=>'string'],'expected_activities'=>['type'=>'integer','minimum'=>1,'maximum'=>100000]],
                'required'=>['topic_id','title','expected_activities'],'additionalProperties'=>false]],
            'rules'=>['type'=>'object','additionalProperties'=>['type'=>'object','properties'=>[
                'mode'=>['type'=>'string','enum'=>Policy::MODES],'manual_open'=>['type'=>'boolean'],
                'local_time'=>['type'=>'string','description'=>'WordPress local time YYYY-MM-DDTHH:MM'],'days'=>['type'=>'integer','minimum'=>0,'maximum'=>3650],
            ],'required'=>['mode'],'additionalProperties'=>false]],
        ],'required'=>['enabled','rules'],'additionalProperties'=>false];
        $schema['required'][]='policy';
        wp_register_ability('tutorlms-content-drip/update-policy',[
            'label'=>'Update Content Drip Policy','description'=>'Replace release rules and optionally activity targets for actual Tutor topics. Omitted release rules are locked; omitting plan preserves the saved plan. Previously saved legacy reservations require explicit reconciliation.','category'=>'tutorlms-content-drip',
            'input_schema'=>$schema,'output_schema'=>['type'=>'object','additionalProperties'=>true],'permission_callback'=>[self::class,'permitted'],
            'execute_callback'=>static fn(array $input)=>Admin::update((int)$input['course_id'],$input['policy']),
            'meta'=>['show_in_rest'=>true,'mcp'=>['public'=>true,'type'=>'tool'],'annotations'=>['readonly'=>false,'destructive'=>false,'idempotent'=>true]],
        ]);
    }
}
