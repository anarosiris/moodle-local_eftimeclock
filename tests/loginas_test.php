<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Tests of "Log in as": nothing is stored on behalf of the student.
 *
 * @package    local_eftimeclock
 * @category   test
 * @copyright  2026 Ana Rosiris Castro Mendez, eLearning Fácil (https://elearningfacil.com)
 * @author     Ana Rosiris Castro Mendez <info@elearningfacil.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_eftimeclock;

use local_eftimeclock\external\acknowledge_consent;
use local_eftimeclock\external\record_time;
use local_eftimeclock\local\config;
use local_eftimeclock\local\timeapi;

/**
 * Somebody using "Log in as" is not the student: no time is stored for the
 * student, the measurement notice is not acknowledged on their behalf and
 * it is not drawn either. The clock is still shown.
 *
 * @package    local_eftimeclock
 * @copyright  2026 Ana Rosiris Castro Mendez, eLearning Fácil (https://elearningfacil.com)
 * @author     Ana Rosiris Castro Mendez <info@elearningfacil.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(record_time::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(acknowledge_consent::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(hook_callbacks::class)]
final class loginas_test extends \advanced_testcase {
    /**
     * The free clock measures in these tests even where the PRO suite is in the tree.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        config::set_superseded_for_tests(false);
    }

    /**
     * Back to the real lookup.
     */
    protected function tearDown(): void {
        config::set_superseded_for_tests(null);
        parent::tearDown();
    }

    /**
     * Prepares course, activity and student.
     *
     * @return array [course, cm, student]
     */
    private function setup_course(): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id]);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        return [$course, get_coursemodule_from_instance('page', $page->id), $student];
    }

    /**
     * The clock endpoint stores nothing for the student during a "Log in
     * as" session, and stores again once the student is the one logged in.
     *
     * @return void
     */
    public function test_log_in_as_records_no_time(): void {
        global $DB;
        [$course, $cm, $student] = $this->setup_course();

        $this->setAdminUser();
        \core\session\manager::loginas((int) $student->id, \context_system::instance());
        $this->assertTrue(\core\session\manager::is_loggedinas());
        $result = record_time::execute((int) $course->id, (int) $cm->id, 0, 60, 'tokenL');
        $this->assertSame(['sessionid' => 0, 'duration' => 0], $result);
        $this->assertSame(0, $DB->count_records('local_eftimeclock_session'));

        // The student, logged in normally, is measured as always.
        $this->setUser($student);
        $this->assertFalse(\core\session\manager::is_loggedinas());
        $result = record_time::execute((int) $course->id, (int) $cm->id, 0, 60, 'tokenS');
        $this->assertSame(60, $result['duration']);
        $this->assertSame(1, $DB->count_records('local_eftimeclock_session'));
        $this->assertEquals(60, timeapi::get_course_time((int) $student->id, (int) $course->id));
    }

    /**
     * The measurement notice is the student's to acknowledge: during a "Log
     * in as" session nothing is stored.
     *
     * @return void
     */
    public function test_notice_is_not_acknowledged_on_behalf_of_the_student(): void {
        global $DB;
        [, , $student] = $this->setup_course();
        $sid = (int) $student->id;

        $this->setAdminUser();
        \core\session\manager::loginas($sid, \context_system::instance());
        $this->assertTrue(\core\session\manager::is_loggedinas());
        $this->assertSame(['acknowledged' => false], acknowledge_consent::execute());
        $this->assertFalse($DB->record_exists('user_preferences', ['name' => 'local_eftimeclock_consent']));

        // The student, logged in normally, acknowledges it as always.
        $this->setUser($student);
        $this->assertSame(['acknowledged' => true], acknowledge_consent::execute());
        $this->assertNotEmpty(get_user_preferences('local_eftimeclock_consent', null, $sid));
    }

    /**
     * The notice is not drawn in a "Log in as" session (the clock still
     * is); the student sees both.
     *
     * @return void
     */
    public function test_notice_is_not_shown_while_logged_in_as(): void {
        [$course, $cm, $student] = $this->setup_course();
        set_config('showbanner', 1, 'local_eftimeclock');

        $footer = function () use ($course, $cm): string {
            global $PAGE, $OUTPUT;
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/page/view.php', ['id' => $cm->id]);
            $PAGE->set_cm($cm, $course);
            $PAGE->set_pagelayout('incourse');
            $OUTPUT = $PAGE->get_renderer('core');
            $hook = new \core\hook\output\before_footer_html_generation($OUTPUT);
            hook_callbacks::before_footer_html_generation($hook);
            return $hook->get_output();
        };

        $this->setAdminUser();
        \core\session\manager::loginas((int) $student->id, \context_system::instance());
        $this->assertTrue(\core\session\manager::is_loggedinas());
        $html = $footer();
        $this->assertStringNotContainsString('id="etc-consent"', $html);
        $this->assertStringNotContainsString('local_eftimeclock_acknowledge_consent', $html);
        // The clock is still there for whoever looks at the page as the student.
        $this->assertStringContainsString('id="etc-widget"', $html);
        $this->assertStringContainsString('local_eftimeclock_record_time', $html);

        $this->setUser($student);
        $html = $footer();
        $this->assertStringContainsString('id="etc-consent"', $html);
        $this->assertStringContainsString('local_eftimeclock_acknowledge_consent', $html);
    }
}
