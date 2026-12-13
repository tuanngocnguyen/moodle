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

/**
 * Course completion status for a particular user/course
 *
 * @package core_completion
 * @category completion
 * @copyright 2009 Catalyst IT Ltd
 * @author Aaron Barnes <aaronb@catalyst.net.nz>
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot.'/completion/data_object.php');

/**
 * Course completion status for a particular user/course
 *
 * @package core_completion
 * @category completion
 * @copyright 2009 Catalyst IT Ltd
 * @author Aaron Barnes <aaronb@catalyst.net.nz>
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_completion extends data_object {

    /* @var string $table Database table name that stores completion information */
    public $table = 'course_completions';

    /* @var array $required_fields Array of required table fields, must start with 'id'. */
    public $required_fields = array('id', 'userid', 'course',
        'timeenrolled', 'timestarted', 'timecompleted', 'reaggregate');

    /* @var int $userid User ID */
    public $userid;

    /* @var int $course Course ID */
    public $course;

    /* @var int Time of course enrolment {@link completion_completion::mark_enrolled()} */
    public $timeenrolled;

    /**
     * Time the user started their course completion {@link completion_completion::mark_inprogress()}
     * @var int
     */
    public $timestarted;

    /* @var int Timestamp of course completion {@link completion_completion::mark_complete()} */
    public $timecompleted;

    /* @var int Flag to trigger cron aggregation (timestamp) */
    public $reaggregate;

    /** @var float user's course grade. */
    public $gradefinal;

    /** @var int|null The reaggregate flag this object was loaded or last saved with, used to detect intended changes. */
    private $storedreaggregate = null;

    /** @var array|null The lock factory, with the database and the configuration it was created for. */
    private static ?array $lockfactory = null;

    /**
     * Constructor.
     *
     * @param array $params required parameters and their values for this data object
     * @param mixed $fetch if false, do not attempt to fetch from the database, see {@see data_object::__construct()}
     */
    public function __construct($params = null, $fetch = true) {
        parent::__construct($params, $fetch);
        $this->storedreaggregate = $this->reaggregate;
    }

    /**
     * Finds and returns a data_object instance based on params.
     *
     * @param array $params associative arrays varname = >value
     * @return data_object instance of data_object or false if none found.
     */
    public static function fetch($params) {
        $cache = cache::make('core', 'coursecompletion');

        $key = $params['userid'] . '_' . $params['course'];
        if ($hit = $cache->get($key)) {
            return $hit['value'];
        }

        $tocache = self::fetch_helper('course_completions', __CLASS__, $params);
        $cache->set($key, ['value' => $tocache]);
        return $tocache;
    }

    /**
     * Return status of this completion
     *
     * @return bool
     */
    public function is_complete() {
        return (bool) $this->timecompleted;
    }

    /**
     * Mark this user as started (or enrolled) in this course
     *
     * If the user is already marked as started, no change will occur
     *
     * @param integer $timeenrolled Time enrolled (optional)
     * @return  int|null id of completion record on successful update.
     */
    public function mark_enrolled($timeenrolled = null) {

        if ($this->timeenrolled === null) {

            if ($timeenrolled === null) {
                $timeenrolled = time();
            }

            $this->timeenrolled = $timeenrolled;
        }

        return $this->_save(['timeenrolled' => $timeenrolled ?? time()]);
    }

    /**
     * Mark this user as inprogress in this course
     *
     * If the user is already marked as inprogress, the time will not be changed
     *
     * @param integer $timestarted Time started (optional)
     * @return  int|null id of completion record on successful update.
     */
    public function mark_inprogress($timestarted = null) {

        $timenow = time();

        // Set reaggregate flag
        $this->reaggregate = $timenow;
        // This is always an intended change, even if the flag was already set to the same time. The flag may have been
        // cleared in the database since, and it would otherwise look unchanged when saving within the same second.
        $this->storedreaggregate = null;

        if (!$timestarted) {
            $timestarted = $timenow;
        }

        if (!$this->timestarted) {
            $this->timestarted = $timestarted;
        }

        return $this->_save(['timestarted' => $timestarted]);
    }

    /**
     * Mark this user complete in this course
     *
     * This generally happens when the required completion criteria
     * in the course are complete.
     *
     * @param integer $timecomplete Time completed (optional)
     * @return  int|null id of completion record on successful update.
     */
    public function mark_complete($timecomplete = null) {
        // Never change a completion time.
        if ($this->timecompleted) {
            return null;
        }

        // Use current time if nothing supplied.
        if (!$timecomplete) {
            $timecomplete = time();
        }

        // Set time complete.
        $this->timecompleted = $timecomplete;
        // Save record. Nothing is returned if another request has already completed the course.
        $result = $this->_save(['timecompleted' => $timecomplete]);

        if (!$result) {
            return null;
        }

        $data = $this->get_record_data();
        \core\event\course_completed::create_from_completion($data)->trigger();

        // Notify user.
        $course = get_course($data->course);
        $messagesubject = get_string('coursecompleted', 'completion');
        $options = new stdClass();
        $options->context = context_course::instance($course->id);
        $a = [
            'coursename' => format_string(get_course_display_name_for_list($course), true, $options),
            'courselink' => (string) new moodle_url('/course/view.php', array('id' => $course->id)),
        ];
        $messagebody = get_string('coursecompletedmessage', 'completion', $a);
        $messageplaintext = html_to_text($messagebody);

        $eventdata = new \core\message\message();
        $eventdata->courseid          = $course->id;
        $eventdata->component         = 'moodle';
        $eventdata->name              = 'coursecompleted';
        $eventdata->userfrom          = core_user::get_noreply_user();
        $eventdata->userto            = $data->userid;
        $eventdata->notification      = 1;
        $eventdata->subject           = $messagesubject;
        $eventdata->fullmessage       = $messageplaintext;
        $eventdata->fullmessageformat = FORMAT_HTML;
        $eventdata->fullmessagehtml   = $messagebody;
        $eventdata->smallmessage      = $messageplaintext;

        if ($courseimage = \core_course\external\course_summary_exporter::get_course_image($course)) {
            $eventdata->customdata  = [
                'notificationpictureurl' => $courseimage,
            ];
        }
        message_send($eventdata);

        return $result;
    }

    /**
     * Save course completion status
     *
     * This method creates a course_completions record if none exists
     *
     * @param array $newtimes The times being set by this save, indexed by field name.
     * @return int|null id of completion record on successful update, null if there was nothing to update.
     */
    private function _save(array $newtimes = []) {
        global $DB;

        if (isset($this->id) && empty($this->id)) {
            // An id which is set but empty is not valid, and update() reports it.
            $this->update();
            return null;
        }

        // Every save is serialised and applied to the current record, as concurrent requests may hold outdated data.
        $lock = $this->get_lock();
        try {
            // Within a transaction the record is never read from a read replica, which may be outdated.
            $transaction = $DB->start_delegated_transaction();
            try {
                $existing = $DB->get_record($this->table, ['userid' => $this->userid, 'course' => $this->course]);
                $result = $this->save_record($existing, $newtimes);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            return $result;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Store this object, given the record which is currently in the database.
     *
     * @param stdClass|false $existing The current course_completions record, false if there is none.
     * @param array $newtimes The times being set by this save, indexed by field name.
     * @return int|null id of completion record on successful update, null if there was nothing to update.
     */
    private function save_record(stdClass|false $existing, array $newtimes): ?int {
        global $DB;

        if ($existing) {
            if ($this->adopt_completed_record($existing, $newtimes)) {
                return null;
            }
            // Update the current record, without losing anything another request has stored.
            $this->merge_existing_record($existing);
        } else {
            // There is no record (any longer), so it has to be created.
            if (!empty($this->id)) {
                // The record was deleted after this object was loaded, so the data which came from it must not be restored.
                $this->timeenrolled = $newtimes['timeenrolled'] ?? null;
                $this->timestarted = $newtimes['timestarted'] ?? null;
                $this->timecompleted = $newtimes['timecompleted'] ?? null;
                if ((int) $this->reaggregate === (int) $this->storedreaggregate) {
                    $this->reaggregate = 0;
                }
            }
            $this->id = null;
        }

        if ($this->timeenrolled === null) {
            $this->timeenrolled = 0;
        }

        // Make sure timestarted is not null, the existing record may not have been started either.
        if (!$this->timestarted) {
            $this->timestarted = 0;
        }

        // Save record
        if ($existing) {
            $success = $this->update();
        } else {
            // Make sure reaggregate field is not null
            if (!$this->reaggregate) {
                $this->reaggregate = 0;
            }

            try {
                $success = $this->insert();
            } catch (dml_write_exception $e) {
                // Another request may still have created the record, if the lock could not be obtained or was released
                // before an outer transaction was committed. In that case the record is updated instead.
                $existing = $DB->get_record($this->table, ['userid' => $this->userid, 'course' => $this->course]);
                if (!$existing) {
                    throw $e;
                }
                if ($this->adopt_completed_record($existing, $newtimes)) {
                    return null;
                }
                $this->merge_existing_record($existing);
                $success = $this->update();
            }
        }

        if (!$success) {
            return null;
        }

        $this->storedreaggregate = $this->reaggregate;
        // The cache is updated before the lock is released, so that concurrent saves update it in the same order.
        $this->update_cache();

        return $this->id;
    }

    /**
     * Adopt the stored record if this save is completing a course which another request has already completed.
     *
     * @param stdClass $existing The current course_completions record.
     * @param array $newtimes The times being set by this save, indexed by field name.
     * @return bool Whether the stored record was adopted, in which case there is nothing left to save.
     */
    private function adopt_completed_record(stdClass $existing, array $newtimes): bool {
        if (empty($newtimes['timecompleted']) || empty($existing->timecompleted)) {
            return false;
        }

        self::set_properties($this, $existing);
        $this->storedreaggregate = $this->reaggregate;
        $this->update_cache();
        return true;
    }

    /**
     * Get the lock used to serialise writes of the course completion record for this user and course.
     *
     * Completion must keep working when the lock can not be obtained, so the save is not blocked in that case.
     *
     * @return \core\lock\lock|null The lock, null if it could not be obtained in time.
     */
    private function get_lock(): ?\core\lock\lock {
        global $CFG, $DB;

        // Lock factories are never freed, as they register a shutdown function. Reuse it, as cron may save many completions.
        $config = $CFG->lock_factory ?? 'auto';
        if (self::$lockfactory === null || self::$lockfactory['db'] !== $DB || self::$lockfactory['config'] !== $config) {
            self::$lockfactory = [
                'db' => $DB,
                'config' => $config,
                'factory' => \core\lock\lock_config::get_lock_factory('core_completion'),
            ];
        }
        $lockfactory = self::$lockfactory['factory'];
        $resource = "course_completion_{$this->userid}_{$this->course}";
        // Within a transaction, the request holding the lock may itself be waiting for a row written by this transaction.
        // That can only be resolved by giving up on the lock, so do not wait for long.
        $timeout = $DB->is_transaction_started() ? 1 : 10;
        $lock = $lockfactory->get_lock($resource, $timeout);
        if (!$lock) {
            debugging("Could not obtain the lock '{$resource}', saving the course completion without it.", DEBUG_DEVELOPER);
            return null;
        }

        return $lock;
    }

    /**
     * Adopt the record which is currently stored, so that saving this object updates it without losing its data.
     *
     * Times that are already set in the existing record are never changed, and the reaggregate flag of the
     * existing record is kept unless it was changed in this object.
     *
     * @param stdClass $existing The current course_completions record.
     */
    private function merge_existing_record(stdClass $existing): void {
        $this->id = $existing->id;

        foreach (['timeenrolled', 'timestarted', 'timecompleted'] as $field) {
            if (!empty($existing->$field)) {
                $this->$field = $existing->$field;
            }
        }

        if ((int) $this->reaggregate === (int) $this->storedreaggregate) {
            $this->reaggregate = $existing->reaggregate;
        }
    }

    /**
     * Store this record in the course completion cache, and reset the cached course progress.
     */
    private function update_cache(): void {
        // Update the cached record.
        $cache = cache::make('core', 'coursecompletion');
        $data = $this->get_record_data();
        $key = $data->userid . '_' . $data->course;
        $cache->set($key, ['value' => $data]);

        // Purge the per-request progress cache so this course completion change is seen immediately.
        \cache::make_from_params(\cache_store::MODE_REQUEST, 'core', 'course_progress')->purge();
    }
}
