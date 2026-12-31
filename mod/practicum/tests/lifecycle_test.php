<?php
// GPL v3 or later.
namespace mod_practicum;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot.'/mod/practicum/lib.php');
/** Tests activity policies against the real question engine. */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_practicum\local\attempts::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_practicum\local\blueprint::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_practicum\local\attempt_navigation::class)]
final class lifecycle_test extends \advanced_testcase {
    private function setup_activity(string $mode = 'exam'): array {
        $this->resetAfterTest(); $this->setAdminUser();
        $g=$this->getDataGenerator(); $course=$g->create_course();
        $p=$g->create_module('practicum', ['course'=>$course->id,'mode'=>$mode,'timelimit'=>60,
            'blockcount'=>[2,1], 'blocktype'=>['ipv4_network','ipv4_network'], 'blockprefix'=>['24','8,16']]);
        $u=$g->create_user();$g->enrol_user($u->id,$course->id,'student');$this->setUser($u);
        return [$p,$u,\context_module::instance($p->cmid)];
    }
    public function test_same_task_in_two_blocks_uses_each_blocks_prefixes(): void {
        [$activity, $user, $context] = $this->setup_activity();
        $activity->blocks = local\blueprint::from_form((object)[
            'selectionmode' => 'advanced', 'blocktype' => [['ipv4_network'], ['ipv4_network']],
            'blockprefix' => [[12, 25], [29, 30]], 'blockcount' => [3, 5],
        ]);
        $attempt = local\attempts::start($activity, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $plan = json_decode($attempt->plan, true);
        $counts = ['12,25' => 0, '29,30' => 0];
        foreach ($usage->get_slots() as $slot) {
            $question = $usage->get_question($slot);
            $allowed = $plan[$slot - 1]['settings']['prefixes'];
            $this->assertSame(implode(',', $allowed), $question->prefixes);
            $this->assertContains($question->prefix, $allowed);
            $counts[$question->prefixes]++;
        }
        $this->assertSame(['12,25' => 3, '29,30' => 5], $counts);
    }

    public function test_learning_topic_question_engine_grading_and_saved_theory(): void {
        global $DB;
        foreach (['training', 'exam'] as $mode) {
            [$activity, $user, $context] = $this->setup_activity($mode);
            $activity->blocks = local\blueprint::from_form((object)[
                'learningtopic' => local\learning_topic::IPV4_ORDER, 'topiccount' => 2,
            ]);
            $DB->set_field('practicum', 'blocks', $activity->blocks, ['id' => $activity->id]);
            $attempt = local\attempts::start($activity, $context, $user->id);
            $plan = $attempt->plan;
            $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
            $this->assertCount(4, $usage->get_slots());
            foreach ($usage->get_slots() as $slot) {
                $question = $usage->get_question($slot);
                $this->assertContains($question->exercise['type'], ['nextip', 'previousip']);
                $usage->process_action($slot, $question->get_correct_response());
            }
            \question_engine::save_questions_usage_by_activity($usage);
            $DB->set_field('practicum', 'blocks', json_encode([
                ['type' => 'ipv4_network', 'count' => 1, 'prefixes' => [24]],
            ]), ['id' => $activity->id]);
            $finished = local\attempts::process($attempt->id, null, true);
            $this->assertEquals(100, $finished->grade);
            $this->assertSame($plan, $finished->plan);
            $settings = array_column(json_decode($finished->plan, true), 'settings');
            $this->assertCount(2, array_filter($settings,
                fn($setting) => local\learning_topic::from_blocks([$setting]) !== ''));
        }
    }

    public function test_exam_snapshot_resume_grade_and_limit(): void {
        global $DB;
        [$p,$u,$c]=$this->setup_activity();
        $a=local\attempts::start($p,$c,$u->id);
        $this->assertEquals($a->id,local\attempts::start($p,$c,$u->id)->id);
        $usage=\question_engine::load_questions_usage_by_activity($a->usageid);
        $this->assertCount(3,$usage->get_slots());
        $snapshot=[];
        foreach($usage->get_slots() as $slot){
            $q=$usage->get_question($slot);$snapshot[]=$q->ip.'/'.$q->prefix;
            $this->assertSame('text',$q->answermode);
            $usage->process_action($slot,$q->get_correct_response());
        }
        \question_engine::save_questions_usage_by_activity($usage);
        $DB->set_field('practicum','mode','training',['id'=>$p->id]);
        $a=local\attempts::process($a->id,null,true);
        $this->assertEquals(100,$a->grade);
        $this->assertSame('exam',$a->mode);
        $loaded=\question_engine::load_questions_usage_by_activity($a->usageid);
        $this->assertSame($snapshot,array_map(fn($s)=>$loaded->get_question($s)->ip.'/'.$loaded->get_question($s)->prefix,$loaded->get_slots()));
        $grade=$DB->get_record_sql('SELECT g.* FROM {grade_grades} g JOIN {grade_items} i ON i.id=g.itemid WHERE i.itemmodule=? AND i.iteminstance=? AND g.userid=?',['practicum',$p->id,$u->id]);
        $this->assertEquals(100,$grade->rawgrade);
        $this->expectException(\moodle_exception::class);
        local\attempts::start($p,$c,$u->id);
    }
    public function test_training_check_returns_to_question_but_finish_returns_to_result(): void {
        [$p, $user, $context] = $this->setup_activity('training');
        $attempt = local\attempts::start($p, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $slots = $usage->get_slots();
        $question = $usage->get_question_attempt(end($slots));
        $post = [$question->get_behaviour_field_name('submit') => 1];
        $url = local\attempt_navigation::after_submit($attempt, $post);
        $this->assertSame($question->get_outer_question_div_unique_id(), parse_url($url->out(false), PHP_URL_FRAGMENT));
        $this->assertEquals($attempt->id, $url->param('id'));
        $this->assertSame('', parse_url(local\attempt_navigation::after_submit($attempt, [])->out(false), PHP_URL_FRAGMENT));
        $this->assertSame('', parse_url(local\attempt_navigation::after_submit($attempt,
            ['q999999:999_-submit' => 1])->out(false), PHP_URL_FRAGMENT));
        $finished = local\attempts::process($attempt->id, null, true);
        $this->assertSame('', parse_url(local\attempt_navigation::after_submit($finished, $post)->out(false), PHP_URL_FRAGMENT));
        $attempt->mode = 'exam';
        $this->assertSame('', parse_url(local\attempt_navigation::after_submit($attempt, $post)->out(false), PHP_URL_FRAGMENT));
    }

    public function test_random_pool_resume_keeps_plan_after_configuration_edit(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $p = $g->create_module('practicum', [
            'course' => $course->id, 'mode' => 'training', 'selectionmode' => 'random',
            'selectedgroups' => ['files' => 1, 'routing' => 1], 'sharedcount' => 6,
            'sharedprefix' => [26], 'sharedpathmode' => 'mixed',
        ]);
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $context = \context_module::instance($p->cmid);
        $attempt = local\attempts::start($p, $context, $student->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $this->assertCount(6, $usage->get_slots());
        $plan = $attempt->plan;
        $p->blocks = local\blueprint::from_form((object)[
            'selectionmode' => 'each', 'selectedgroups' => ['subnet' => 1],
            'sharedcount' => 1, 'sharedprefix' => [24],
        ]);
        $DB->set_field('practicum', 'blocks', $p->blocks, ['id' => $p->id]);
        $resumed = local\attempts::start($p, $context, $student->id);
        $this->assertEquals($attempt->id, $resumed->id);
        $this->assertSame($plan, $resumed->plan);
        foreach ($usage->get_slots() as $slot) {
            $usage->process_action($slot, $usage->get_question($slot)->get_correct_response());
        }
        \question_engine::save_questions_usage_by_activity($usage);
        $finished = local\attempts::process($attempt->id, null, true);
        $this->assertEquals(100, $finished->grade);
        $next = local\attempts::start($p, $context, $student->id);
        $this->assertCount(count(local\registry::groups()['subnet']), json_decode($next->plan, true));
    }

    public function test_multiselect_blocks_resume_and_grade_with_per_type_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $p = $g->create_module('practicum', [
            'course' => $course->id, 'mode' => 'training', 'selectionmode' => 'advanced',
            'blocktype' => [['ipv4_network', 'linux_move'], ['ipv4_hostcount']],
            'blockcount' => [2, 3], 'blockprefix' => [[26], [24]],
        ]);
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $context = \context_module::instance($p->cmid);
        $attempt = local\attempts::start($p, $context, $student->id);
        $plan = json_decode($attempt->plan, true);
        $counts = array_count_values(array_column($plan, 'type'));
        $this->assertSame(2, $counts['ipv4_network']);
        $this->assertSame(2, $counts['linux_move']);
        $this->assertSame(3, $counts['ipv4_hostcount']);
        $p->blocks = local\blueprint::from_form((object)[
            'blocktype' => [['linux_touch', 'linux_mkdir']], 'blockcount' => [1],
        ]);
        $DB->set_field('practicum', 'blocks', $p->blocks, ['id' => $p->id]);
        $resumed = local\attempts::start($p, $context, $student->id);
        $this->assertEquals($attempt->id, $resumed->id);
        $this->assertSame($attempt->plan, $resumed->plan);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        foreach ($usage->get_slots() as $slot) {
            $usage->process_action($slot, $usage->get_question($slot)->get_correct_response() + ['-submit' => 1]);
        }
        \question_engine::save_questions_usage_by_activity($usage);
        $this->assertEquals(100, local\attempts::process($attempt->id, null, true)->grade);
    }

    public function test_training_can_be_untimed_and_does_not_gradebook(): void {
        global $DB;
        [$p,$u,$c]=$this->setup_activity('training');
        $p->timelimit = 0;
        $DB->set_field('practicum', 'timelimit', 0, ['id' => $p->id]);
        $a=local\attempts::start($p,$c,$u->id);
        $this->assertEquals(0,$a->deadline);
        $usage=\question_engine::load_questions_usage_by_activity($a->usageid);
        $this->assertSame('immediatefeedback',$usage->get_preferred_behaviour());
        $p->timelimit = 60;
        $DB->set_field('practicum', 'timelimit', 60, ['id' => $p->id]);
        $this->assertEquals(0, local\attempts::start($p, $c, $u->id)->deadline);
        local\attempts::process($a->id,null,true);
        $next=local\attempts::start($p,$c,$u->id);
        $this->assertNotEquals($a->id,$next->id);
        $this->assertEquals($next->timestart + 60, $next->deadline);
        $this->assertSame(0,$DB->count_records('grade_grades',['userid'=>$u->id]));
    }

    public static function attempt_modes(): array {
        return ['training' => ['training'], 'exam' => ['exam']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attempt_modes')]
    public function test_deadline_is_frozen_on_start_and_new_attempt_uses_changed_limit(string $mode): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity($mode);
        $attempt = local\attempts::start($activity, $context, $user->id);
        $this->assertEquals($attempt->timestart + 60, $attempt->deadline);
        $activity->timelimit = 120;
        $activity->maxattempts = 0;
        $DB->update_record('practicum', $activity);
        $resumed = local\attempts::start($activity, $context, $user->id);
        $this->assertEquals($attempt->id, $resumed->id);
        $this->assertEquals($attempt->deadline, $resumed->deadline);
        $this->assertSame($attempt->plan, $resumed->plan);
        local\attempts::process($attempt->id, null, true);
        $next = local\attempts::start($activity, $context, $user->id);
        $this->assertEquals($next->timestart + 120, $next->deadline);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attempt_modes')]
    public function test_expiry_keeps_saved_answers_and_rejects_late_answers_in_both_modes(string $mode): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity($mode);
        $attempt = local\attempts::start($activity, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $slots = $usage->get_slots();
        // Save one correct response through the same POST processing used by the page.
        $qa = $usage->get_question_attempt($slots[0]);
        $post = ['slots' => (string)$slots[0],
            $qa->get_control_field_name('sequencecheck') => $qa->get_sequence_check_count(),
            $qa->get_qt_field_name('answer') => $qa->get_question()->get_correct_response()['answer']];
        $saved = local\attempts::process($attempt->id, $post);
        $this->assertEquals(0, $saved->timefinish);
        // Also check one question in training; the last question stays unanswered.
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $response = $usage->get_question($slots[1])->get_correct_response();
        if ($mode === 'training') { $response['-submit'] = 1; }
        $usage->process_action($slots[1], $response);
        \question_engine::save_questions_usage_by_activity($usage);
        $qa = $usage->get_question_attempt($slots[2]);
        $latepost = ['slots' => (string)$slots[2],
            $qa->get_control_field_name('sequencecheck') => $qa->get_sequence_check_count(),
            $qa->get_qt_field_name('answer') => $qa->get_question()->get_correct_response()['answer']];
        $DB->set_field('practicum_attempts', 'deadline', time() - local\attempts::SUBMISSION_GRACE - 1, ['id' => $attempt->id]);
        $finished = local\attempts::process($attempt->id, $latepost);
        $this->assertGreaterThan(0, $finished->timefinish);
        $this->assertEqualsWithDelta(200 / 3, $finished->grade, 0.00001);
        $this->assertSame($attempt->plan, $finished->plan);
        $review = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        foreach ($slots as $slot) { $this->assertTrue($review->get_question_state($slot)->is_finished()); }
        $this->assertArrayNotHasKey('answer', $review->get_question_attempt($slots[2])->get_last_qt_data());
        $this->assertEquals($DB->get_record('practicum_attempts', ['id' => $attempt->id]),
            local\attempts::process($attempt->id, $latepost, true));
        if ($mode === 'training') {
            $this->assertSame(0, $DB->count_records('grade_grades', ['userid' => $user->id]));
        } else {
            $grade = $DB->get_record_sql('SELECT g.* FROM {grade_grades} g
                JOIN {grade_items} i ON i.id = g.itemid
                WHERE i.itemmodule = ? AND i.iteminstance = ? AND g.userid = ?',
                ['practicum', $activity->id, $user->id]);
            $this->assertEqualsWithDelta($finished->grade, $grade->rawgrade, 0.00001);
        }
    }

    public function test_cron_finishes_training_with_closed_page_but_leaves_untimed_attempt_alone(): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity('training');
        $timed = local\attempts::start($activity, $context, $user->id);
        $DB->set_field('practicum_attempts', 'deadline', time() - local\attempts::SUBMISSION_GRACE - 1, ['id' => $timed->id]);
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $activity->course, 'student');
        $activity->timelimit = 0;
        $untimed = local\attempts::start($activity, $context, $other->id);
        (new task\expire_attempts())->execute();
        $finished = $DB->get_record('practicum_attempts', ['id' => $timed->id], '*', MUST_EXIST);
        $this->assertGreaterThan(0, $finished->timefinish);
        $this->assertEquals(0, $finished->grade);
        $this->assertEquals(0, $DB->get_field('practicum_attempts', 'timefinish', ['id' => $untimed->id]));
        $this->assertSame(0, $DB->count_records('grade_grades', ['userid' => $user->id]));
        (new task\expire_attempts())->execute();
        $this->assertEquals($finished, $DB->get_record('practicum_attempts', ['id' => $timed->id]));
    }
    public function test_deadline_finishes_saved_answers_and_rejects_late_data(): void {
        global $DB;
        [$p,$u,$c]=$this->setup_activity();$a=local\attempts::start($p,$c,$u->id);
        $usage=\question_engine::load_questions_usage_by_activity($a->usageid);
        $post=['slots'=>implode(',',$usage->get_slots())];
        foreach($usage->get_slots() as $slot){
            $qa=$usage->get_question_attempt($slot);
            $post[$qa->get_control_field_name('sequencecheck')]=$qa->get_sequence_check_count();
            $post[$qa->get_qt_field_name('answer')]=$qa->get_question()->get_correct_response()['answer'];
        }
        $DB->set_field('practicum_attempts','deadline',time()-local\attempts::SUBMISSION_GRACE-1,['id'=>$a->id]);
        $a=local\attempts::process($a->id,$post);
        $this->assertGreaterThan(0,$a->timefinish);$this->assertEquals(0,$a->grade);
        $this->assertEquals($a,local\attempts::process($a->id,$post,true));
    }

    public function test_final_post_during_transport_grace_saves_and_grades(): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity();
        $attempt = local\attempts::start($activity, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $post = ['slots' => implode(',', $usage->get_slots())];
        foreach ($usage->get_slots() as $slot) {
            $qa = $usage->get_question_attempt($slot);
            $post[$qa->get_control_field_name('sequencecheck')] = $qa->get_sequence_check_count();
            $post[$qa->get_qt_field_name('answer')] = $qa->get_question()->get_correct_response()['answer'];
        }
        // Retrying a native autosave after a lost acknowledgement must keep final POST checks valid.
        local\attempts::process($attempt->id, $post, false, true);
        local\attempts::process($attempt->id, $post, false, true);
        $DB->set_field('practicum_attempts', 'deadline', time() - 1, ['id' => $attempt->id]);
        // A stale background save must leave the final snapshot a chance to replace it.
        $partial = $post;
        $partial[$qa->get_qt_field_name('answer')] = '';
        $this->assertEquals(0, local\attempts::process($attempt->id, $partial, false, true)->timefinish);
        // A concurrent page load or cron tick must leave time for the final form to arrive.
        $this->assertEquals(0, local\attempts::process($attempt->id)->timefinish);
        $finished = local\attempts::process($attempt->id, $post);
        $this->assertGreaterThan(0, $finished->timefinish);
        $this->assertEquals(100, $finished->grade);
        $this->assertEquals($finished, local\attempts::process($attempt->id, $post, true));
        $grade = $DB->get_record_sql('SELECT g.* FROM {grade_grades} g JOIN {grade_items} i ON i.id=g.itemid
            WHERE i.itemmodule=? AND i.iteminstance=? AND g.userid=?', ['practicum', $activity->id, $user->id]);
        $this->assertEquals(100, $grade->rawgrade);
    }

    public function test_autosaved_partial_work_survives_cron_expiry_and_late_post(): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity();
        $attempt = local\attempts::start($activity, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $slots = $usage->get_slots();
        $qa = $usage->get_question_attempt($slots[0]);
        $answer = $qa->get_question()->get_correct_response()['answer'];
        $post = ['slots' => (string)$slots[0], $qa->get_control_field_name('sequencecheck') => $qa->get_sequence_check_count(),
            $qa->get_qt_field_name('answer') => $answer];
        local\attempts::process($attempt->id, $post, false, true);
        $saved = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $this->assertSame($answer, $saved->get_question_attempt($slots[0])->get_last_qt_var('answer'));
        $this->assertEquals($post[$qa->get_control_field_name('sequencecheck')],
            $saved->get_question_attempt($slots[0])->get_sequence_check_count());
        $DB->set_field('practicum_attempts', 'deadline', time() - local\attempts::SUBMISSION_GRACE - 1,
            ['id' => $attempt->id]);
        (new \mod_practicum\task\expire_attempts())->execute();
        $finished = local\attempts::process($attempt->id, $post, true);
        $this->assertGreaterThan(0, $finished->timefinish);
        $this->assertEqualsWithDelta(100 / 3, (float)$finished->grade, 0.00001);
        $loaded = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $this->assertSame($answer, $loaded->get_question_attempt($slots[0])->get_last_qt_var('answer'));
        $this->assertSame($attempt->plan, $finished->plan);
    }

    public function test_one_attempt_resume_and_repeated_start_never_replaces_questions(): void {
        global $DB;
        [$activity, $user, $context] = $this->setup_activity();
        $attempt = local\attempts::start($activity, $context, $user->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $snapshots = [];
        foreach ($usage->get_slots() as $slot) {
            $snapshots[$slot] = $usage->get_question($slot)->exercise;
        }
        $activity->blocks = json_encode([['type' => 'ipv4_nextip', 'count' => 1, 'prefixes' => [8]]]);
        $DB->set_field('practicum', 'blocks', $activity->blocks, ['id' => $activity->id]);
        for ($i = 0; $i < 3; $i++) {
            $resumed = local\attempts::start($activity, $context, $user->id);
            $this->assertEquals($attempt->id, $resumed->id);
            $this->assertEquals($attempt->usageid, $resumed->usageid);
            $this->assertSame($attempt->plan, $resumed->plan);
            $loaded = \question_engine::load_questions_usage_by_activity($resumed->usageid);
            foreach ($loaded->get_slots() as $slot) {
                $this->assertSame($snapshots[$slot], $loaded->get_question($slot)->exercise);
            }
        }
        local\attempts::process($attempt->id, null, true);
        for ($i = 0; $i < 3; $i++) {
            try {
                local\attempts::start($activity, $context, $user->id);
                $this->fail('A second assessment attempt was created');
            } catch (\moodle_exception $error) {
                $this->assertSame('nomoreattempts', $error->errorcode);
            }
        }
        $this->assertEquals(1, $DB->count_records('practicum_attempts',
            ['practicumid' => $activity->id, 'userid' => $user->id]));
    }
    public function test_once_all_ipv4_categories_resume_and_grade_in_both_modes(): void {
        global $DB;
        $this->resetAfterTest();
        foreach (['training', 'exam'] as $mode) {
            $this->setAdminUser();
            $g = $this->getDataGenerator();
            $course = $g->create_course();
            $types = array_map(fn($type) => 'ipv4_' . $type, \qtype_ipv4\exercise::ALL_TYPES);
            $p = $g->create_module('practicum', [
                'course' => $course->id, 'mode' => $mode, 'selectionmode' => 'once',
                'selectedgroups' => array_fill_keys(array_keys(\qtype_ipv4\exercise\catalog::groups()), 1),
                'sharedprefix' => [26],
            ]);
            $student = $g->create_user();
            $g->enrol_user($student->id, $course->id, 'student');
            $this->setUser($student);
            $context = \context_module::instance($p->cmid);
            $attempt = local\attempts::start($p, $context, $student->id);
            $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
            $this->assertCount(count($types), $usage->get_slots());
            $seen = [];
            $snapshots = [];
            foreach ($usage->get_slots() as $slot) {
                $question = $usage->get_question($slot);
                $seen[] = 'ipv4_' . $question->tasktype;
                if (in_array($question->tasktype, \qtype_ipv4\exercise::SUBNET_TYPES, true)) {
                    $this->assertSame(26, $question->prefix);
                }
                $boolean = in_array($question->tasktype, ['samesubnet', 'assignable'], true);
                $this->assertSame($boolean ? 'choice' : 'text', $question->answermode);
                if ($boolean) {
                    $this->assertEqualsCanonicalizing(['yes', 'no'], $question->choices);
                    $this->assertFalse($question->is_complete_response([]));
                    foreach (['yes', 'no'] as $answer) {
                        $expected = $answer === $question->get_correct_response()['answer'] ? 1.0 : 0.0;
                        $this->assertSame($expected, $question->grade_response(['answer' => $answer])[0]);
                    }
                }
                $this->assertStringNotContainsString('[[', $question->task_text());
                $snapshots[$slot] = $question->exercise;
                $response = $question->get_correct_response();
                if ($mode === 'training') {
                    $response['-submit'] = 1;
                }
                $usage->process_action($slot, $response);
            }
            $this->assertEqualsCanonicalizing($types, $seen);
            \question_engine::save_questions_usage_by_activity($usage);
            // Edits to activity settings must not change a running attempt.
            $DB->set_field('practicum', 'blocks', json_encode([
                ['type' => 'ipv4_network', 'count' => 1, 'prefixes' => [8]],
            ]), ['id' => $p->id]);
            $changed = $DB->get_record('practicum', ['id' => $p->id]);
            $this->assertEquals($attempt->id, local\attempts::start($changed, $context, $student->id)->id);
            $reloaded = \question_engine::load_questions_usage_by_activity($attempt->usageid);
            foreach ($reloaded->get_slots() as $slot) {
                $this->assertSame($snapshots[$slot], $reloaded->get_question($slot)->exercise);
            }
            $finished = local\attempts::process($attempt->id, null, true);
            $this->assertEquals(100, $finished->grade);
        }
    }

    /** Exercise the submitted form fields, autosave and final marks across both question types. */
    #[\PHPUnit\Framework\Attributes\DataProvider('attempt_modes')]
    public function test_pasted_answers_survive_autosave_and_finish(string $mode): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $activity = $generator->create_module('practicum', [
            'course' => $course->id, 'mode' => $mode, 'selectionmode' => 'once',
            'selectedgroups' => array_fill_keys(array_keys(local\registry::groups()), 1),
            'sharedprefix' => [24],
        ]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $attempt = local\attempts::start($activity, \context_module::instance($activity->cmid), $student->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        $responses = [];
        $textslot = null;
        foreach ($usage->get_slots() as $slot) {
            $question = $usage->get_question($slot);
            $answer = $question->get_correct_response()['answer'];
            if (($question->answermode ?? 'text') === 'text') {
                $textslot ??= $slot;
                $answer = "\u{FEFF}" . str_replace(' ', "\u{00A0}", $answer) . "\u{200B}";
            }
            $responses[$slot] = ['answer' => $answer];
        }
        local\attempts::process($attempt->id, $usage->prepare_simulated_post_data($responses), false, true);
        $saved = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        foreach ($responses as $slot => $response) {
            $this->assertSame($response['answer'], $saved->get_question_attempt($slot)->get_last_qt_var('answer'));
        }
        if ($mode === 'training') {
            $responses[$textslot]['-submit'] = 1;
        }
        $finished = local\attempts::process($attempt->id, $saved->prepare_simulated_post_data($responses), true);
        $review = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        foreach ($review->get_slots() as $slot) {
            $this->assertSame(1.0, $review->get_question_fraction($slot), $review->get_question($slot)->tasktype);
        }
        $this->assertEquals(100, $finished->grade);
        $review->regrade_all_questions();
        $this->assertEquals(count($responses), $review->get_total_mark());
    }

    /** A missing field is different from a learner explicitly clearing their answer. */
    #[\PHPUnit\Framework\Attributes\DataProvider('attempt_modes')]
    public function test_partial_form_keeps_saved_answers_and_respects_an_explicit_clear(string $mode): void {
        [$activity, $student, $context] = $this->setup_activity($mode);
        $attempt = local\attempts::start($activity, $context, $student->id);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        [$manual, $automatic, $cleared] = $usage->get_slots();
        $answers = [];
        foreach ($usage->get_slots() as $slot) {
            $answers[$slot] = $usage->get_question($slot)->get_correct_response();
        }
        $first = $usage->prepare_simulated_post_data([$manual => $answers[$manual], $cleared => $answers[$cleared]]);
        local\attempts::process($attempt->id, $first);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        local\attempts::process($attempt->id, $usage->prepare_simulated_post_data($answers), false, true);

        // The sequence fields arrived for all slots. Only the third answer field actually arrived.
        $partial = $usage->prepare_simulated_post_data([$manual => [], $automatic => [], $cleared => ['answer' => '']]);
        local\attempts::process($attempt->id, $partial, false, true);
        $result = local\attempts::process($attempt->id, $partial, true);
        $review = \question_engine::load_questions_usage_by_activity($attempt->usageid);
        foreach ([$manual, $automatic] as $slot) {
            $this->assertSame($answers[$slot]['answer'], $review->get_question_attempt($slot)->get_last_qt_var('answer'));
            $this->assertSame(1.0, $review->get_question_fraction($slot));
        }
        $this->assertTrue($review->get_question_state($cleared)->is_gave_up());
        $this->assertSame('', $review->get_question_attempt($cleared)->get_last_qt_var('answer'));
        $this->assertEqualsWithDelta(200 / 3, $result->grade, 0.00001);
    }

    /** Feedback must reflect Moodle's grade, including a teacher's correction. */
    public function test_review_icon_follows_the_recorded_grade(): void {
        global $PAGE, $OUTPUT;
        [, , $context] = $this->setup_activity();
        $this->setAdminUser();
        $usage = \question_engine::make_questions_usage_by_activity('core_question', $context);
        $usage->set_preferred_behaviour('deferredfeedback');
        $usage->add_question(local\registry::get('ipv4_network')->create_question(['prefixes' => [24]], $context->id));
        $usage->add_question(local\registry::get('linux_copyfile')->create_question(['pathmode' => 'relative'], $context->id));
        $usage->start_all_questions();
        foreach ($usage->get_slots() as $slot) {
            $usage->process_action($slot, ['answer' => '255.255.255.255/24']);
        }
        $usage->finish_all_questions();
        $options = new \question_display_options();
        $options->readonly = true;
        $options->correctness = \question_display_options::VISIBLE;
        foreach ($usage->get_slots() as $slot) {
            $qa = $usage->get_question_attempt($slot);
            $renderer = $qa->get_question()->get_renderer($PAGE);
            $this->assertSame(0.0, $qa->get_fraction());
            $html = $renderer->formulation_and_controls($qa, $options);
            $this->assertStringContainsString($OUTPUT->pix_icon('i/grade_incorrect', get_string('incorrect', 'question')), $html);
            $usage->manual_grade($slot, 'Accepted after review', '1', FORMAT_PLAIN);
            $this->assertEquals(1, $qa->get_fraction());
            $html = $renderer->formulation_and_controls($qa, $options);
            $this->assertStringContainsString($OUTPUT->pix_icon('i/grade_correct', get_string('correct', 'question')), $html);
        }
    }

    public function test_unknown_family_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        local\blueprint::plan([['type'=>'shell_exec','count'=>1,'prefixes'=>[24]]]);
    }
    public function test_unauthorised_user_cannot_start(): void {
        [$p,$u,$c]=$this->setup_activity();$other=$this->getDataGenerator()->create_user();
        $this->expectException(\required_capability_exception::class);
        local\attempts::start($p,$c,$other->id);
    }
    public function test_privacy_deletes_owned_attempt_and_usage(): void {
        global $DB;
        [$p,$u,$c]=$this->setup_activity();$a=local\attempts::start($p,$c,$u->id);
        $contexts=\mod_practicum\privacy\provider::get_contexts_for_userid($u->id);
        $this->assertContains((int)$c->id,array_map('intval',$contexts->get_contextids()));
        $approved=new \core_privacy\local\request\approved_contextlist($u,'mod_practicum',[$c->id]);
        \mod_practicum\privacy\provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists('practicum_attempts',['id'=>$a->id]));
        $this->assertFalse($DB->record_exists('question_usages',['id'=>$a->usageid]));
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('attempt_modes')]
    public function test_backup_restore_settings_and_finished_attempt(string $mode): void {
        global $CFG,$DB,$USER;
        require_once($CFG->dirroot.'/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot.'/backup/util/includes/restore_includes.php');
        [$p,$u,$c]=$this->setup_activity($mode);$a=local\attempts::start($p,$c,$u->id);
        local\attempts::process($a->id,null,true);$this->setAdminUser();
        $target=$this->getDataGenerator()->create_course();
        $bc=new \backup_controller(\backup::TYPE_1COURSE,$p->course,\backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,\backup::MODE_GENERAL,$USER->id);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid=$bc->get_backupid();$bc->execute_plan();$results=$bc->get_results();$bc->destroy();
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname(
            $results['backup_destination'],make_backup_temp_directory($backupid));
        $rc=new \restore_controller($backupid,$target->id,\backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,$USER->id,\backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());$rc->execute_plan();$rc->destroy();
        $restored=$DB->get_record('practicum',['course'=>$target->id],'*',MUST_EXIST);
        $this->assertSame($p->blocks,$restored->blocks);
        $this->assertEquals($p->timelimit, $restored->timelimit);
        $ra=$DB->get_record('practicum_attempts',['practicumid'=>$restored->id],'*',MUST_EXIST);
        $this->assertSame($mode, $ra->mode);
        $this->assertEquals(60, $ra->deadline - $ra->timestart);
        $original=\question_engine::load_questions_usage_by_activity($a->usageid);
        $copy=\question_engine::load_questions_usage_by_activity($ra->usageid);
        $this->assertCount(3,$copy->get_slots());
        foreach($copy->get_slots() as $slot){
            $this->assertSame($original->get_question($slot)->ip,$copy->get_question($slot)->ip);
        }
    }
}
