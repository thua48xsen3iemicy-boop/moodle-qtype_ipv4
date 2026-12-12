<?php
// Moodle plugin, GPL v3 or later.
namespace mod_practicum\local;
defined('MOODLE_INTERNAL') || die();

/** Keep the failing form field and translation key together during planning. */
final class settings_error extends \invalid_parameter_exception {
    public function __construct(public string $field, public string $key, public ?object $details = null) {
        parent::__construct($field . ' ' . $key);
    }
}
