<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core_completion;

use completion_completion;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for completion_completion.
 *
 * @package    core_completion
 * @copyright  2026 Moodle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \completion_completion
 */
final class completion_completion_test extends \advanced_testcase {
    /**
     * Saving a stale object must not fail when a concurrent request already created the record.
     */
    public function test_mark_inprogress_with_existing_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();

        // Simulates two requests that both found no cached record.
        $stale = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $other = new completion_completion(['userid' => $user->id, 'course' => $course->id]);

        $firsttime = time() - 100;
        $this->assertNotEmpty($other->mark_inprogress($firsttime));
        $this->assertNotEmpty($stale->mark_inprogress(time()));

        $records = $DB->get_records('course_completions', ['userid' => $user->id, 'course' => $course->id]);
        $this->assertCount(1, $records);
        $this->assertEquals($firsttime, reset($records)->timestarted);
    }

    /**
     * A normal first save inserts a single record.
     */
    public function test_mark_inprogress_creates_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();

        $completion = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $started = time() - 50;
        $id = $completion->mark_inprogress($started);

        $this->assertNotEmpty($id);
        $record = $DB->get_record('course_completions', ['userid' => $user->id, 'course' => $course->id], '*', MUST_EXIST);
        $this->assertEquals($id, $record->id);
        $this->assertEquals($started, $record->timestarted);
        $this->assertEquals(0, $record->timecompleted);
    }

    /**
     * A stale object adopts the id of the record created by another request and refreshes the cache.
     */
    public function test_stale_object_adopts_existing_record(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();

        $stale = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $other = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $otherid = $other->mark_inprogress(time() - 100);

        $staleid = $stale->mark_inprogress();
        $this->assertEquals($otherid, $staleid);
        $this->assertEquals($otherid, $stale->id);
        $this->assertEquals(1, $DB->count_records('course_completions', ['userid' => $user->id, 'course' => $course->id]));

        $cached = \cache::make('core', 'coursecompletion')->get($user->id . '_' . $course->id);
        $this->assertEquals($otherid, $cached['value']->id);
    }

    /**
     * An already recorded completion time is kept when a stale object saves.
     */
    public function test_stale_object_keeps_existing_timecompleted(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();

        $stale = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $DB->insert_record('course_completions', [
            'userid' => $user->id,
            'course' => $course->id,
            'timeenrolled' => 10,
            'timestarted' => 20,
            'timecompleted' => 30,
            'reaggregate' => 0,
        ]);

        $stale->mark_inprogress(time());

        $record = $DB->get_record('course_completions', ['userid' => $user->id, 'course' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(10, $record->timeenrolled);
        $this->assertEquals(20, $record->timestarted);
        $this->assertEquals(30, $record->timecompleted);
        $this->assertGreaterThan(0, $record->reaggregate);
    }

    /**
     * Different users in the same course get separate records.
     */
    public function test_separate_users_get_separate_records(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $id1 = (new completion_completion(['userid' => $user1->id, 'course' => $course->id]))->mark_inprogress();
        $id2 = (new completion_completion(['userid' => $user2->id, 'course' => $course->id]))->mark_inprogress();

        $this->assertNotEquals($id1, $id2);
        $this->assertEquals(2, $DB->count_records('course_completions', ['course' => $course->id]));
    }

    /**
     * Saving inside a transaction works and defers releasing the lock until shutdown.
     */
    public function test_mark_inprogress_inside_transaction(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();

        $stale = new completion_completion(['userid' => $user->id, 'course' => $course->id]);
        $other = new completion_completion(['userid' => $user->id, 'course' => $course->id]);

        $transaction = $DB->start_delegated_transaction();
        $other->mark_inprogress(time() - 100);
        $stale->mark_inprogress();
        $transaction->allow_commit();

        $this->assertEquals(1, $DB->count_records('course_completions', ['userid' => $user->id, 'course' => $course->id]));
    }
}
