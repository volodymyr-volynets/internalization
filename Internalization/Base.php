<?php

/*
 * This file is part of Numbers Framework.
 *
 * (c) Volodymyr Volynets <volodymyr.volynets@gmail.com>
 *
 * This source file is subject to the Apache 2.0 license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Numbers\Internalization\Internalization;

use Helper\File;
use Numbers\Internalization\Internalization\DataSource\Groups;
use Numbers\Internalization\Internalization\DataSource\Translations;
use Numbers\Internalization\Internalization\Model\Translation\Missing;

class Base
{
    /**
     * Translations
     *
     * @var array
     */
    private static $translations = [];

    /**
     * Localizations
     *
     * @var array
     */
    private static $localizations = [];

    /**
     * Missing translations
     *
     * @var array
     */
    private static $missing = [];

    /**
     * Options
     *
     * @var array
     */
    public static $options;

    /**
     * Initialize
     *
     * @param array $options
     */
    public function init(array $options): array
    {
        // load groups
        $groups = Groups::getStatic();
        $group_id = \Application::get('flag.global.__in_group_id');
        // if we are passing locale code from frontend apps
        $locale_code = \Application::get('flag.global.__in_locale_code');
        if (!empty($locale_code)) {
            foreach ($groups as $k => $v) {
                if (str_starts_with($v['locale_code'], $locale_code)) {
                    $group_id = $k;
                    \Application::set('flag.global.__in_group_id', $group_id);
                    break;
                }
            }
        }
        // determine group
        $final_group = [];
        if (!empty($groups[$group_id ?? ''])) {
            $final_group = $groups[$group_id];
        } elseif (!empty($options['group_id']) && !empty($groups[$options['group_id']])) {
            $final_group = $groups[$options['group_id']];
        }
        if (!empty($final_group)) {
            $options = array_merge_hard($options, $final_group);
        }
        // user settings
        $user_settings = \User::get('internalization');
        if (!empty($user_settings)) {
            foreach ($user_settings as $k => $v) {
                if (empty($v)) {
                    unset($user_settings[$k]);
                }
            }
        }
        $options = self::$options = array_merge_hard($options, $user_settings);
        return $options;
    }

    /**
     * Localize
     *
     * @param string|array $key
     * @param mixed $text
     * @param array $options
     *      bool main_locale
     *      string locale_code
     *      bool __as_json
     *      numeric __plural
     * @return string
     */
    public function loc(string|array $key, mixed $text = '', array $options = []): string
    {
        // json string
        if (is_string($key) && is_json($key, ['is_object' => true])) {
            $temp = json_decode($key, true);
            $key = [];
            // db sorts the keys
            foreach ($temp as $k => $v) {
                if (str_starts_with($k, 'NF.')) {
                    $key[$k] = $v;
                }
            }
            $key = $key + $temp;
        }
        // if we have composite key
        if (is_array($key)) {
            $composite = $key;
            $key = array_key_first($composite);
            $text = $composite[$key] ?? $text;
            unset($composite[$key]);
            // put extra values into options for further processing
            foreach ($composite as $k => $v) {
                $options[$k] = $v;
            }
        }
        // determine if we need to search in models
        $parts = explode('.', $key);
        $is_form = $parts[1] == 'Form';
        $found = false;
        $original_text = $text;
        // plural
        $is_plural_check = array_key_exists('__plural', $options);
        // process json files
        $temp = explode('.', $key, 3);
        $dir = \Application::get(['application', 'path_full']) . DIRECTORY_SEPARATOR . 'Miscellaneous' . DIRECTORY_SEPARATOR . 'Localization' . DIRECTORY_SEPARATOR;
        $filename = $temp[0] . '.' . $temp[1] . '.json';
        $filekey = $temp[0] . '.' . $temp[1];
        $locale_key = $temp[2];
        $locale_code = $options['locale_code'] ?? self::$options['locale_code'];
        $default_locale = \Application::get('flag.global.loc.default_locale') ?? 'en_CA.UTF-8';
        // if we need to fetch from main locale
        if (!empty($options['main_locale'])) {
            goto main_locale_only;
        }
        if (!isset(self::$localizations[$locale_code][$filekey])) {
            if (file_exists($dir . $locale_code . DIRECTORY_SEPARATOR . $filename)) {
                self::$localizations[$locale_code][$filekey] = File::readJSON($dir . $locale_code . DIRECTORY_SEPARATOR . $filename);
            } else {
                self::$localizations[$locale_code][$filekey] = [];
            }
        }
        if (isset(self::$localizations[$locale_code][$filekey][$locale_key])) {
            $text = self::$localizations[$locale_code][$filekey][$locale_key];
            if ($is_plural_check) {
                $text = $this->checkForPlural($text, self::$localizations[$locale_code][$filekey], $locale_key, $options['__plural']);
            }
            $found = true;
        } elseif ($locale_code !== $default_locale) { // if we do not have that localized we load from default locale
            main_locale_only:
                        if (file_exists($dir . $default_locale . DIRECTORY_SEPARATOR . $filename)) {
                            self::$localizations[$default_locale][$filekey] = File::readJSON($dir . $default_locale . DIRECTORY_SEPARATOR . $filename);
                        } else {
                            self::$localizations[$default_locale][$filekey] = [];
                        }
            if (isset(self::$localizations[$default_locale][$filekey][$locale_key])) {
                $text = self::$localizations[$default_locale][$filekey][$locale_key];
                if ($is_plural_check) {
                    $text = $this->checkForPlural($text, self::$localizations[$default_locale][$filekey], $locale_key, $options['__plural']);
                }
                $found = true;
            }
        }
        // if not found
        if (!$found && $is_form) {
            $parts[1] = 'Model';
            return loc(implode('.', $parts), $original_text);
        }
        // return json for one time use
        if (!empty($options['__as_json'])) {
            $result = array_merge_hard([$key => $original_text], $options);
            unset($result['__as_json']);
            return json_encode($result);
        }
        // process params
        if ($text && strpos($text, '{') !== false) {
            $matches = [];
            if (preg_match_all('/{(.*?)}/', $text, $matches, PREG_PATTERN_ORDER)) {
                foreach ($matches[1] as $v) {
                    // values from configuration
                    if (strpos($v, 'config://') !== false) {
                        $options[$v] = \Application::get(str_replace('config://', '', $v));
                    }
                    $text = str_replace('{' . $v . '}', $options[$v], $text);
                }
            }
        }
        return html_entity_decode($text ?? '');
    }

    /**
     * Check for plural
     *
     * @param string $text
     * @param array $localizations
     * @param string $key
     * @param mixed $plural
     * @return string
     */
    protected function checkForPlural(string $text, array & $localizations, string $key, mixed $plural): string
    {
        $plural = floatval($plural);
        $settings = array_key_extract_by_prefix($localizations, $key, false, false);
        ksort($settings);
        foreach ($settings as $k => $v) {
            if (!str_starts_with($k, '[') || !str_ends_with($k, ']')) {
                continue;
            }
            $from = explode('-', trim_begin_and_end($k, '[]'));
            if ($from[1] == 'N') {
                $from[1] = PHP_INT_MAX;
            }
            $from[0] = intval($from[0]);
            $from[1] = intval($from[1]);
            if (between($plural, $from[0], $from[1])) {
                return $v;
            }
        }
        return $text;
    }

    /**
     * Get
     *
     * @param int $i18n
     * @param mixed $text
     * @param array $options
     */
    public function get($i18n, $text, array $options = [])
    {
        // lazy load translations
        $from_language = $options['from_language'] ?? 'sm0';
        $to_language = self::$options['language_code'] ?? 'sm0';
        $organization_id = self::$options['organization_id'] ?? 0;
        if (!isset(self::$translations[$from_language][$to_language])) {
            $this->loadTranslations($from_language, $to_language, $organization_id, 0);
        }
        // try to ge it by i18n
        $i18n = abs(intval($i18n));
        $translated = false;
        if (empty($i18n)) {
            // some texts we skip
            if (in_array($text . '', [' ', '&nbsp;', '-', '', '  '])) {
                $result = $text;
                $skip_translation_symbol = true;
                goto finish;
            }
            // integers and floats
            if (is_numeric($text)) {
                $result = \Format::id($text);
                $skip_translation_symbol = true;
                goto finish;
            }
        }
        // if we have i18n
        if (!empty($i18n) && isset(self::$translations[$from_language][$to_language]['i18n::id::' . $i18n])) {
            $result = self::$translations[$from_language][$to_language]['i18n::id::' . $i18n];
            goto finish;
        }
        // we translate if language is not system
        if ($to_language != 'sm0') {
            // continue logic
            $hash = $text;
            if (strlen($hash) > 40) {
                $hash = sha1($hash);
            }
            if (array_key_exists($hash, self::$translations[$from_language][$to_language])) {
                $result = self::$translations[$from_language][$to_language][$hash];
                $translated = true;
            } else {
                $result = $text;
                // put data into missing
                if ($to_language != 'eng' && $to_language != 'sm0' && \Tenant::id() <= 1) {
                    self::$missing[$from_language][$to_language][$result] = 1;
                }
            }
        } else {
            $result = $text;
        }
        finish:
                // append translation symbol for system language
                if (\Debug::$debug && empty($options['skip_i_symbol']) && \Application::get('flag.global.__content_type') == 'text/html' && empty($skip_translation_symbol) && empty($options['skip_translation_symbol']) && $to_language == 'sm0') {
                    $color = $translated ? 'blue' : 'red';
                    $result .= '<span style="color: ' . $color . '; font-weight: bold:"><span style="display:none"> (</span>i<span style="display:none">)</span></span>';
                }
        return $result;
    }

    /**
     * Load translations
     *
     * @param string $from_language
     * @param string $to_language
     * @param int $organization_id
     * @param int $javascript
     */
    private function loadTranslations(string $from_language, string $to_language, int $organization_id, int $javascript)
    {
        $model = new Translations();
        self::$translations[$from_language][$to_language] = $model->get(['where' => [
            'from_language' => $from_language,
            'to_language' => $to_language,
            'organization_id' => $organization_id,
            'javascript' => $javascript
        ]]);
    }

    /**
     * Destroy
     */
    public function destroy()
    {
        if (!empty(self::$missing)) {
            $model = new Missing();
            $model->db_object->begin();
            // step 1. create temporary table, insert missing translations
            $model->db_object->createTempTable('temp_missing_translations', [
                'from_language_code' => ['type' => 'text'],
                'from_text' => ['type' => 'text'],
                'to_language_code' => ['type' => 'text'],
                'organization_id' => ['domain' => 'organization_id', 'null' => true]
            ]);
            $data = [];
            foreach (self::$missing as $k => $v) {
                foreach ($v as $k2 => $v2) {
                    foreach ($v2 as $k3 => $v4) {
                        $data[] = [
                            'from_language_code' => $k,
                            'from_text' => $k3,
                            'to_language_code' => $k2,
                            'organization_id' => self::$options['organization_id']
                        ];
                    }
                }
            }
            $model->db_object->insert('temp_missing_translations', $data);
            // step 2. create non existing translations
            $query = $model->queryBuilder()->insert();
            $query->columns([
                'in_translmiss_tenant_id',
                'in_translmiss_id',
                'in_translmiss_from_language_code',
                'in_translmiss_from_text',
                'in_translmiss_to_language_code',
                'in_translmiss_organization_id'
            ]);
            $query->values(function (& $query) use ($model) {
                $query->select()->from('temp_missing_translations', 'a');
                $query->columns([
                    'in_translmiss_tenant_id' => \Tenant::id(),
                    'in_translmiss_id' => "nextval_extended(" . $model->db_object->cast("'in_translation_missing_in_translmiss_id_seq'", "varchar") . ", " . \Tenant::id() . ", 0)",
                    'in_translmiss_from_language_code' => 'a.from_language_code',
                    'in_translmiss_from_text' => 'a.from_text',
                    'in_translmiss_to_language_code' => 'a.to_language_code',
                    'in_translmiss_organization_id' => 'a.organization_id'
                ]);
                // join
                $query->join('LEFT', new Missing(), 'b', 'ON', [
                    ['AND', ['b.in_translmiss_from_language_code', '=', 'a.from_language_code', true], false],
                    ['AND', ['b.in_translmiss_from_text', '=', 'a.from_text', true], false],
                    ['AND', ['b.in_translmiss_to_language_code', '=', 'a.to_language_code', true], false]
                ]);
                $query->join('LEFT', new Model\Translations(), 'c', 'ON', [
                    ['AND', ['c.in_translation_from_language_code', '=', 'a.from_language_code', true], false],
                    ['AND', ['c.in_translation_from_text', '=', 'a.from_text', true], false],
                    ['AND', ['c.in_translation_to_language_code', '=', 'a.to_language_code', true], false]
                ]);
                // where
                $query->where('AND', ['b.in_translmiss_from_language_code', 'IS', null]);
                $query->where('AND', ['c.in_translation_from_language_code', 'IS', null]);
            });
            $query->query();
            // commit
            $model->db_object->commit();
        }
    }

    /**
     * Options groups
     *
     * @param array $options
     * @return array
     */
    public function optionsGroups(array $options = []): array
    {
        return Model\Groups::optionsActiveStatic($options);
    }
}
