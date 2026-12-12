<?php
// Moodle plugin, GPL v3 or later.
/** @package mod_practicum
 * @copyright 2026 Practicum contributors
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_practicum\local;
defined('MOODLE_INTERNAL') || die();
/** Immutable planning input. New task families register through registry. */
final class blueprint {
    public const MAX_QUESTIONS = 500;

    /** Validate the running total before discarding the original row index. */
    private static function add_count(int $total, int $count, int $types, string $field): int {
        if ($count < 1 || $count > self::MAX_QUESTIONS) {
            throw new settings_error($field, 'invalidcount');
        }
        $total += $count * $types;
        if ($total > self::MAX_QUESTIONS) {
            throw new settings_error($field, 'toomanyquestions', (object)[
                'total' => $total, 'limit' => self::MAX_QUESTIONS,
            ]);
        }
        return $total;
    }

    public static function from_form(object $data): string {
        $topic = $data->learningtopic ?? '';
        if ($topic !== '') {
            try {
                $blocks = learning_topic::blocks($topic, (int)($data->topiccount ?? 4));
            } catch (\invalid_parameter_exception $e) {
                throw new settings_error('topiccount', 'invalidtopiccount');
            }
            self::validate($blocks);
            return json_encode($blocks, JSON_THROW_ON_ERROR);
        }
        $blocks = [];
        $mode = $data->selectionmode ?? 'advanced';
        if (!in_array($mode, ['advanced', 'each', 'random', 'once'], true)) {
            throw new \invalid_parameter_exception('Invalid selection mode');
        }
        if ($mode !== 'advanced') {
            $groups = $data->selectedgroups ?? [];
            $individualtypes = $data->selectedtypes ?? [];
            if (!is_array($groups) || !is_array($individualtypes)) {
                throw new \invalid_parameter_exception('Invalid selection');
            }
            $groups = array_keys(array_filter($groups));
            if (!empty($data->selectalltypes)) {
                $groups = [];
                $individualtypes = array_keys(registry::labels());
            }
            $types = registry::expand_selection($groups, $individualtypes);
            if (!$types) {
                throw new settings_error('selectedtypes', 'missingtypes');
            }
            $prefixes = $data->sharedprefix ?? [];
            if (!is_array($prefixes) || (!$prefixes && array_filter($types, fn($type) => str_starts_with($type, 'ipv4_')))) {
                throw new settings_error('sharedprefix', 'invalidprefixes');
            }
            foreach ($prefixes as $prefix) {
                if (!preg_match('/^([1-9]|[12][0-9]|30)$/D', (string)$prefix)) {
                    throw new settings_error('sharedprefix', 'invalidprefixes');
                }
            }
            $blocks = [['selection' => $mode, 'types' => array_values(array_unique($types)),
                'count' => $mode === 'once' ? 1 : (int)($data->sharedcount ?? 0),
                'prefixes' => array_values(array_unique(array_map('intval', $prefixes))),
                'pathmode' => 'random']];
            $blocks[0]['selectalltypes'] = !empty($data->selectalltypes);
            if ($groups) {
                $blocks[0]['groups'] = $groups;
                $blocks[0]['individualtypes'] = array_values(array_unique($individualtypes));
            }
            self::validate($blocks);
            return json_encode($blocks, JSON_THROW_ON_ERROR);
        }
        // Preserve form indexes through validation, even when zero-count rows are skipped.
        foreach (($data->blockcount ?? []) as $i => $count) {
            if ((int)$count === 0) { continue; }
            $types = $data->blocktype[$i] ?? [];
            if (is_string($types)) {
                // Legacy forms submitted a single type per block.
                $types = [$types];
            }
            if (!is_array($types) || !$types) {
                throw new settings_error("blocktype[$i]", 'missingtypes');
            }
            try {
                $types = registry::expand_selection([], $types);
            } catch (\invalid_parameter_exception $e) {
                throw new settings_error("blocktype[$i]", 'missingtypes');
            }
            $prefixes = [];
            if (array_filter($types, fn($type) => !str_starts_with($type, 'linux_'))) {
                $selected = $data->blockprefix[$i] ?? [];
                if (!is_array($selected)) {
                    // Accept legacy comma-separated prefix submissions.
                    $selected = explode(',', $selected);
                }
                if (!$selected) {
                    throw new settings_error("blockprefix[$i]", 'invalidprefixes');
                }
                foreach ($selected as $prefix) {
                    if (!preg_match('/^([1-9]|[12][0-9]|30)$/D', (string)$prefix)) {
                        throw new settings_error("blockprefix[$i]", 'invalidprefixes');
                    }
                }
                $prefixes = array_values(array_unique(array_map('intval', $selected)));
            }
            if (count($types) > 1) {
                // Reuse per-type planning; retain the row grouping when reopening the form.
                $blocks[$i] = ['selection' => 'each', 'layout' => 'block', 'types' => $types,
                    'count' => (int)$count, 'prefixes' => $prefixes, 'pathmode' => 'random'];
            } else if (str_starts_with($types[0], 'linux_')) {
                $blocks[$i] = ['type' => $types[0], 'count' => (int)$count, 'pathmode' => 'random'];
            } else {
                $blocks[$i] = ['type' => $types[0], 'count' => (int)$count, 'prefixes' => $prefixes];
            }
        }
        self::validate($blocks);
        return json_encode(array_values($blocks), JSON_THROW_ON_ERROR);
    }

    public static function validate(array $blocks): void {
        $total = 0;
        foreach ($blocks as $i => $block) {
            if (isset($block['selection'])) {
                if (!in_array($block['selection'], ['each', 'random', 'once'], true) ||
                        (($block['selection'] === 'once') && ($block['count'] ?? null) !== 1) ||
                        empty($block['types']) || !is_array($block['types']) ||
                        count(array_unique($block['types'])) !== count($block['types'])) {
                    throw new \invalid_parameter_exception('Invalid selection');
                }
                foreach ($block['types'] as $type) {
                    registry::get($type)->validate($block);
                }
            } else {
                registry::get($block['type'])->validate($block);
            }
            $advanced = !isset($block['selection']) || ($block['layout'] ?? '') === 'block';
            $field = $advanced ? "blockcount[$i]" : 'sharedcount';
            $total = self::add_count($total, $block['count'], self::multiplier($block), $field);
        }
        if (!$total) {
            throw new settings_error('blockcount[0]', 'emptyblocks');
        }
    }

    private static function multiplier(array $block): int {
        return in_array($block['selection'] ?? '', ['each', 'once'], true) ? count($block['types']) : 1;
    }

    public static function plan(array $blocks): array {
        self::validate($blocks);
        $plan = [];
        foreach ($blocks as $block) {
            $types = $block['types'] ?? [$block['type']];
            $count = $block['count'] * self::multiplier($block);
            for ($i = 0; $i < $count; $i++) {
                $type = ($block['selection'] ?? '') === 'random'
                    ? $types[random_int(0, count($types) - 1)] : $types[$i % count($types)];
                $settings = isset($block['selection']) ? ['type' => $type, 'count' => $block['count']] : $block;
                if (str_starts_with($type, 'linux_')) {
                    $settings['pathmode'] = $block['pathmode'];
                } else {
                    $settings['prefixes'] = $block['prefixes'];
                }
                $plan[] = ['type' => $type, 'version' => 1, 'settings' => $settings];
            }
        }
        shuffle($plan);
        return $plan;
    }
}
