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
 * Availability password - Condition (Check whether the user has entered the required password)
 *
 * @package    availability_password
 * @copyright  2016 Davo Smith, Synergy Learning UK on behalf of Alexander Bias, Ulm University <alexander.bias@uni-ulm.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace availability_password;

use cm_info;
use core_availability\info;
use core_availability\info_module;

/**
 * Condition main class
 * @package    availability_password
 * @copyright  2016 Davo Smith, Synergy Learning UK on behalf of Alexander Bias, Ulm University <alexander.bias@uni-ulm.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class condition extends \core_availability\condition {
    /**
     * The number of wrong passwords a user can submit for an activity within the throttle period.
     */
    const MAX_FAILED_ATTEMPTS = 10;
    /**
     * The throttle period in seconds after the first wrong password, after which wrong passwords are counted anew.
     */
    const FAILED_ATTEMPTS_PERIOD = 900;
    /**
     * The configured password for this condition.
     *
     * @var string
     */
    protected $password = '';
    /**
     * Stores arrays of accepted password hashes, indexed by userid, courseid and cmid.
     * Loaded per user and course from database table availability_password_grant.
     *
     * The userid is part of the key as the current user can change within one request (e.g. in adhoc tasks).
     * The courseid is part of the key as availability can be checked for activities in multiple courses within one request.
     *
     * @var null|string[][][][]
     */
    protected static $passwordsaccepted = null;

    /**
     * condition constructor.
     * @param object $structure the configured settings for this instance
     */
    public function __construct($structure) {
        // Use isset() instead of empty() as '0' is a valid password and cast to string to allow strict comparisons.
        if (isset($structure->password)) {
            $this->password = (string) $structure->password;
        }
    }

    /**
     * Should correctly entered passwords be stored in the user session
     * or in the DB
     * @return bool true if passwords are stored in the session
     */
    private function remember_session() {
        static $remember = null;
        if ($remember === null) {
            // Get the "Remember password entered" setting from the plugin's settings page.
            // It is cached for the rest of the request as it is checked for every password condition.
            $remember = get_config('availability_password', 'remember');
        }
        return ($remember === 'session');
    }

    /**
     * Determines whether a particular item is currently available
     * according to this availability condition.
     *
     * If implementations require a course or modinfo, they should use
     * the get methods in $info.
     *
     * The $not option is potentially confusing. This option always indicates
     * the 'real' value of NOT. For example, a condition inside a 'NOT AND'
     * group will get this called with $not = true, but if you put another
     * 'NOT OR' group inside the first group, then a condition inside that will
     * be called with $not = false. We need to use the real values, rather than
     * the more natural use of the current value at this point inside the tree,
     * so that the information displayed to users makes sense.
     *
     * @param bool $not Set true if we are inverting the condition
     * @param info $info Item we're checking
     * @param bool $grabthelot Performance hint: if true, caches information
     *   required for all course-modules, to make the front page and similar
     *   pages work more quickly (works only for current user)
     * @param int $userid User ID to check availability for
     * @return bool True if available
     */
    public function is_available($not, info $info, $grabthelot, $userid) {
        if (!$info instanceof info_module) {
            return true; // This should only ever be set against activities, not sections.
        }

        $cm = $info->get_course_module();
        $ret = $this->is_available_internal($cm, $userid);

        return ($not xor $ret);
    }

    /**
     * Obtains a string describing this restriction (whether or not
     * it actually applies). Used to obtain information that is displayed to
     * students if the activity is not available to them, and for staff to see
     * what conditions are.
     *
     * The $full parameter can be used to distinguish between 'staff' cases
     * (when displaying all information about the activity) and 'student' cases
     * (when displaying only conditions they don't meet).
     *
     * If implementations require a course or modinfo, they should use
     * the get methods in $info.
     *
     * The special string <AVAILABILITY_CMNAME_123/> can be returned, where
     * 123 is any number. It will be replaced with the correctly-formatted
     * name for that activity.
     *
     * @param bool $full Set true if this is the 'full information' view
     * @param bool $not Set true if we are inverting the condition
     * @param info $info Item we're checking
     * @return string Information string (for admin) about all restrictions on
     *   this item
     */
    public function get_description($full, $not, info $info) {
        global $USER, $PAGE;
        static $jsadded = false;

        if (!$info instanceof info_module) {
            return ''; // Should only be possible against activities, not sections.
        }
        $cm = $info->get_course_module();

        if ($not) {
            $str = get_string('requires_nopassword', 'availability_password');
        } else {
            $str = get_string('requires_password', 'availability_password');
        }
        if (!$full || !$this->is_available($not, $info, false, $USER->id)) {
            $url = new \core\url('/availability/condition/password/index.php', ['id' => $cm->id]);
            $str = \core\output\html_writer::link($url, $str, ['class' => 'availability_password-popup']);

            if (!$jsadded) {
                $PAGE->requires->strings_for_js(
                    ['enterpassword', 'wrongpassword', 'passwordintro', 'passwordprotection'],
                    'availability_password'
                );
                $PAGE->requires->strings_for_js(['submit', 'cancel'], 'core');

                $jsadded = true;
                $PAGE->requires->yui_module('moodle-availability_password-popup', 'M.availability_password.popup.init');
            }
        }
        return $str;
    }

    /**
     * Obtains a representation of the options of this condition as a string,
     * for debugging.
     *
     * @return string Text representation of parameters
     */
    protected function get_debug_string() {
        // The configured password is output in cleartext on purpose. This is developer-only debug output and the
        // password is stored in cleartext in the availability tree anyway, so redacting it here would not hide anything.
        return 'Password = ' . $this->password;
    }

    /**
     * Saves tree data back to a structure object.
     *
     * @return \stdClass Structure object (ready to be made into JSON format)
     */
    public function save() {
        return (object) ['type' => 'password', 'password' => $this->password];
    }

    /**
     * Check the given password against the condition's password and return true
     * if they match.
     *
     * @param string $password
     * @return bool
     */
    private function check_password($password) {
        // Use a constant-time and type-safe comparison.
        return hash_equals($this->password, (string) $password);
    }

    /**
     * Get the hash of the given password which is stored to remember that a user has entered the password.
     *
     * The hash is deterministic to allow looking it up in the database. It is salted with the cmid
     * so that the same password produces different hashes in different activities.
     * Please note that db/upgrade.php computes the same hash to convert the cleartext passwords of earlier versions.
     *
     * @param int $cmid The course module ID.
     * @param string $password The password.
     * @return string The SHA-256 hash as a hexadecimal string.
     */
    public static function get_password_hash(int $cmid, string $password): string {
        return hash('sha256', $cmid . ':' . $password);
    }

    /**
     * Record the fact that the given user has correctly entered the password.
     *
     * @param cm_info $cm
     * @param int $userid
     */
    private function save_available(cm_info $cm, $userid) {
        global $USER, $DB;

        if ($this->is_available_internal($cm, $userid)) {
            return; // Password already marked as accepted.
        }

        // Only remember the hash of the password to avoid storing the password in cleartext a second time.
        $passwordhash = self::get_password_hash($cm->id, $this->password);

        if ($this->remember_session()) {
            // Store in the session.
            if ($userid != $USER->id) {
                return; // With per-session remembering, only the current user can save passwords.
            }
            if (!isset($USER->availability_password)) {
                $USER->availability_password = [];
            }
            if (!isset($USER->availability_password[$cm->id])) {
                $USER->availability_password[$cm->id] = [];
            }
            $USER->availability_password[$cm->id][] = $passwordhash;
        } else {
            // Save the hash of the entered password in the DB, in case the password is changed or there are multiple passwords
            // on an activity (no idea why that would be done, but, in theory, it is supported by the code).
            $ins = (object) [
                'courseid' => $cm->course,
                'cmid' => $cm->id,
                'userid' => $userid,
                'passwordhash' => $passwordhash,
            ];
            $DB->insert_record('availability_password_grant', $ins, false);
        }

        self::$passwordsaccepted = null; // Clear the static cache (just in case).
    }

    /**
     * Internal check to see if the password has been entered for this condition.
     *
     * Depending on the "Remember password entered" setting, the accepted passwords are looked up
     * in the session of the current user or in the database table availability_password_grant.
     * Only the salted hashes of the accepted passwords are stored, so the hash of the configured password
     * is compared with them.
     *
     * @param cm_info $cm
     * @param int $userid
     * @return bool
     */
    private function is_available_internal(cm_info $cm, $userid) {
        global $USER, $DB;

        // Compute the hash of the configured password which is compared with the stored hashes.
        $passwordhash = self::get_password_hash($cm->id, $this->password);

        // Case 1: The availability is checked for another user than the current user.
        if ($userid != $USER->id) {
            // The session of another user is not accessible, so the password can never be accepted
            // if the passwords are remembered per session.
            if ($this->remember_session()) {
                return false; // Only remember whilst the user is logged in.
            }
            // Not the current user - just load a single record.
            // This is not cached as checks for other users are rare (e.g. in reports or in tasks).
            $cond = ['cmid' => $cm->id, 'userid' => $userid, 'passwordhash' => $passwordhash];
            return $DB->record_exists('availability_password_grant', $cond);
        }

        // Case 2: The availability is checked for the current user and the passwords are remembered per session.
        if ($this->remember_session()) {
            // Current user, check the user session directly as it always belongs to the current user.
            // The session data is not copied to the static cache as this would not save anything,
            // so the static cache below is only used if the accepted passwords are stored in the database.
            if (!isset($USER->availability_password[$cm->id])) {
                return false;
            }
            return in_array($passwordhash, $USER->availability_password[$cm->id], true);
        }

        // Case 3: The availability is checked for the current user and the passwords are remembered in the database.
        // As this check runs for every password-protected activity on a course page, the accepted passwords
        // are loaded once per user and course and kept in the static cache for the rest of the request.
        if (!isset(self::$passwordsaccepted[$userid][$cm->course])) {
            // Current user, load the results for the whole course from the database.
            $cond = ['courseid' => $cm->course, 'userid' => $userid];
            $recs = $DB->get_records('availability_password_grant', $cond);
            // Initialise the course entry even if there are no records to avoid querying the database again.
            self::$passwordsaccepted[$userid][$cm->course] = [];
            foreach ($recs as $rec) {
                self::$passwordsaccepted[$userid][$cm->course][$rec->cmid][] = $rec->passwordhash;
            }
        }

        // Check to see if the user has entered the correct password.
        // There can be multiple accepted hashes per activity if the password was changed or if there are
        // multiple password conditions on the activity, so the hash of this condition's password must be among them.
        if (!isset(self::$passwordsaccepted[$userid][$cm->course][$cm->id])) {
            return false;
        }
        return in_array($passwordhash, self::$passwordsaccepted[$userid][$cm->course][$cm->id], true);
    }

    /**
     * Tidy up the password accepted records when the activity is deleted.
     * @param \core\event\course_module_deleted $event
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event) {
        global $DB;
        $cmid = $event->contextinstanceid;
        $DB->delete_records('availability_password_grant', ['cmid' => $cmid]);
    }

    /**
     * Tidy up the password accepted records when the course is deleted.
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event) {
        global $DB;
        $courseid = $event->contextinstanceid;
        $DB->delete_records('availability_password_grant', ['courseid' => $courseid]);
    }

    /**
     * Tidy up the password accepted records when the user is deleted.
     * @param \core\event\user_deleted $event
     */
    public static function user_deleted(\core\event\user_deleted $event) {
        global $DB;
        $userid = $event->contextinstanceid;
        $DB->delete_records('availability_password_grant', ['userid' => $userid]);
    }

    /**
     * Checks the given password against the restrictions set for the given cm.
     * If the password matches, then that restriction is marked as being met.
     *
     * Every submission for a cm with a password restriction is logged with a password_accepted or
     * password_rejected event to make repeated wrong passwords (e.g. brute-force attempts) auditable.
     *
     * After MAX_FAILED_ATTEMPTS wrong passwords of a user for a cm, further submissions are refused
     * until FAILED_ATTEMPTS_PERIOD seconds have passed since the first wrong password.
     *
     * @param cm_info $cm
     * @param string $password
     * @param int $userid (optional)
     * @return bool
     * @throws \moodle_exception if the user has submitted too many wrong passwords for the cm
     */
    public static function submit_password_for_cm(cm_info $cm, $password, $userid = null) {
        global $USER;

        if ($userid === null) {
            $userid = $USER->id;
        }
        // Do not log anything if the activity has no password condition, as no password could unlock it anyway
        // and rejected events for such activities would only add noise to the logs.
        $pconds = self::get_password_conditions($cm);
        if (!$pconds) {
            return false;
        }

        // Count the wrong passwords per user and cm and refuse further submissions if there were too many of them.
        $cache = \core_cache\cache::make_from_params(
            \core_cache\store::MODE_APPLICATION,
            'availability_password',
            'failedattempts'
        );
        $cachekey = $userid . '_' . $cm->id;
        $failed = $cache->get($cachekey);
        if ($failed === false || $failed['since'] < time() - self::FAILED_ATTEMPTS_PERIOD) {
            $failed = ['count' => 0, 'since' => time()];
        }
        if ($failed['count'] >= self::MAX_FAILED_ATTEMPTS) {
            throw new \moodle_exception('toomanyattempts', 'availability_password', '', self::FAILED_ATTEMPTS_PERIOD / 60);
        }

        $correct = false;
        // An empty password is never correct.
        if ((string) $password !== '') {
            foreach ($pconds as $pcond) {
                if ($pcond->check_password($password)) {
                    $pcond->save_available($cm, $userid);
                    $correct = true;
                }
            }
        }

        // Log the submission, but never the entered password itself.
        $params = [
            'context' => $cm->context,
            'relateduserid' => $userid,
        ];
        if ($correct) {
            $event = event\password_accepted::create($params);
        } else {
            $event = event\password_rejected::create($params);
        }
        $event->trigger();

        if ($correct) {
            $cache->delete($cachekey);
        } else {
            $failed['count']++;
            $cache->set($cachekey, $failed);
        }

        return $correct;
    }

    /**
     * Does this cm have any password restrictions configured?
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function has_password_condition(cm_info $cm) {
        $pconds = self::get_password_conditions($cm);
        return (bool)$pconds;
    }

    /**
     * Internal method to retrieve any and all password conditions for the given cm.
     *
     * @param cm_info $cm
     * @return condition[]
     */
    private static function get_password_conditions(cm_info $cm) {
        // A cm without any availability restriction has no availability tree.
        if ($cm->availability === null) {
            return [];
        }
        $info = new info_module($cm);
        $tree = $info->get_availability_tree();
        return $tree->get_all_children('\\availability_password\\condition');
    }
}
