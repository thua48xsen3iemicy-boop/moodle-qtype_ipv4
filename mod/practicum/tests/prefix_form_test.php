<?php
// Moodle plugin, GPL v3 or later.
namespace mod_practicum;
defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/practicum/mod_form.php');

/** Test QuickForm's resolved values after Moodle applies the saved activity data. */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_practicum_mod_form::class)]
final class prefix_form_test extends \advanced_testcase {
    private function open_form(array $settings): \MoodleQuickForm {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php');
        if ($settings) {
            $activity = $generator->create_module('practicum', ['course' => $course->id] + $settings);
            $cm = get_coursemodule_from_id('practicum', $activity->cmid);
            [$cm, , , $data, $section] = get_moduleinfo_data($cm, $course);
        } else {
            [, , $section, $cm, $data] = prepare_new_moduleinfo_data($course, 'practicum', 0);
        }
        $form = new \mod_practicum_mod_form($data, $section->section, $cm, $course);
        $form->set_data($data);
        return (new \ReflectionProperty($form, '_form'))->getValue($form);
    }

    public function test_edit_shared_prefixes_never_adds_extra_defaults(): void {
        $form = $this->open_form([
            'selectionmode' => 'each', 'selectedtypes' => ['ipv4_network'],
            'sharedprefix' => [27], 'sharedcount' => 3,
        ]);
        $this->assertEquals([27], $form->getElement('sharedprefix')->getValue());
        $this->assertEquals(3, $form->getElement('sharedcount')->getValue());
    }

    public function test_advanced_rows_keep_distinct_counts_and_prefixes(): void {
        $form = $this->open_form([
            'selectionmode' => 'advanced', 'blocktype' => [['ipv4_network', 'ipv4_broadcast'], ['ipv4_prefixmask']],
            'blockprefix' => [[12, 25], [29]], 'blockcount' => [3, 5],
        ]);
        $this->assertEquals([12, 25], $form->getElement('blockprefix[0]')->getValue());
        $this->assertEquals([29], $form->getElement('blockprefix[1]')->getValue());
        $this->assertEquals(3, $form->getElement('blockcount[0]')->getValue());
        $this->assertEquals(5, $form->getElement('blockcount[1]')->getValue());
    }

    public function test_new_prefix_fields_are_searchable_and_allow_multiple_masks(): void {
        $form = $this->open_form([]);
        foreach (['sharedprefix', 'blockprefix[0]'] as $field) {
            $element = $form->getElement($field);
            $this->assertInstanceOf(\MoodleQuickForm_autocomplete::class, $element);
            $this->assertTrue($element->getMultiple());
            $this->assertEquals([8, 16, 24], $element->getValue());
        }
        $this->assertEquals(15, $form->getElement('blockcount[0]')->getValue());
    }
}
