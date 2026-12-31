<?php
// Moodle plugin, GPL v3 or later.
namespace qtype_linuxcmd;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/type/linuxcmd/question.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_linuxcmd_question::class)]
final class question_test extends \basic_testcase {
    public function test_pasted_answers_preserve_command_and_permission_checks(): void {
        foreach (['copyfile', 'chmodnumeric', 'modeletters', 'fileaccess'] as $type) {
            $q = new \qtype_linuxcmd_question();
            $q->tasktype = $type;
            $q->start_attempt(new \question_attempt_step(), 1);
            $answer = $q->get_correct_response()['answer'];
            $pasted = "\u{FEFF}" . str_replace(' ', "\u{00A0}", $answer) . "\u{2060}\u{202F}";
            $this->assertSame(1.0, $q->grade_response(['answer' => $pasted])[0]);
            $this->assertFalse($q->is_complete_response(['answer' => "\u{00AD}\u{200B}"]));
            foreach ([$pasted . 'x', $pasted . '; id', str_repeat("\u{200B}", 1400) . $pasted] as $bad) {
                $this->assertSame(0.0, $q->grade_response(['answer' => $bad])[0]);
            }
            $legacy = $q->exercise;
            unset($legacy['inputformat']);
            $step = new \question_attempt_step();
            $step->set_qt_var('_linuxcmd', json_encode($legacy, JSON_THROW_ON_ERROR));
            $q->apply_attempt_state($step);
            $this->assertSame(0.0, $q->grade_response(['answer' => $pasted])[0]);
            $this->assertSame(1.0, $q->grade_response(['answer' => $answer])[0]);
        }
    }

    public function test_saved_condition_survives_changed_template_and_regrades(): void {
        foreach (exercise::TYPES as $type) {
            foreach (exercise::MODES as $mode) {
                $question = new \qtype_linuxcmd_question();
                $question->tasktype = $type;
                $question->pathmode = $mode;
                $step = new \question_attempt_step();
                $question->start_attempt($step, 1);
                $snapshot = $question->exercise;
                $response = $question->get_correct_response();
                $question->tasktype = 'rmdir';
                $question->pathmode = 'absolute';
                $question->apply_attempt_state($step);
                $this->assertSame($snapshot, $question->exercise);
                $this->assertSame($response, $question->get_correct_response());
                $this->assertSame(1.0, $question->grade_response($response)[0]);
                $this->assertSame(0.0, $question->grade_response(['answer' => 'pwd'])[0]);
                $this->assertFalse($question->is_complete_response([]));
            }
        }
    }
}
