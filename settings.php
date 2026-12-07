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
 * Admin settings.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_category(
        'local_lmslabs_coach_category',
        get_string('pluginname', 'local_lmslabs_coach')
    ));

    $ADMIN->add('local_lmslabs_coach_category', new admin_externalpage(
        'local_lmslabs_coach_setup',
        get_string('setup_title', 'local_lmslabs_coach'),
        new moodle_url('/local/lmslabs_coach/setupcheck.php')
    ));

    $ADMIN->add('local_lmslabs_coach_category', new admin_externalpage(
        'local_lmslabs_coach_byok',
        get_string('byok_title', 'local_lmslabs_coach'),
        new moodle_url('/local/lmslabs_coach/byok.php')
    ));
    $ADMIN->add('local_lmslabs_coach_category', new admin_externalpage(
        'local_lmslabs_coach_aiact',
        get_string('aiact_title', 'local_lmslabs_coach'),
        new moodle_url('/local/lmslabs_coach/aiact.php')
    ));
    $ADMIN->add('local_lmslabs_coach_category', new admin_externalpage(
        'local_lmslabs_coach_reports',
        get_string('reports_title', 'local_lmslabs_coach'),
        new moodle_url('/local/lmslabs_coach/reports.php')
    ));

    $settings = new admin_settingpage('local_lmslabs_coach', get_string('settings', 'local_lmslabs_coach'));
    $ADMIN->add('local_lmslabs_coach_category', $settings);

    if ($ADMIN->fulltree) {
        $plugin = 'local_lmslabs_coach';

        // Plan and licence.
        $settings->add(new admin_setting_heading(
            "$plugin/licenceheading",
            get_string('licenceheading', $plugin),
            get_string('licenceheading_desc', $plugin)
        ));
        // A textarea, so long keys wrap instead of running off the page.
        $settings->add(new admin_setting_configtextarea(
            "$plugin/licencekey",
            get_string('licencekey', $plugin),
            get_string('licencekey_desc', $plugin),
            '',
            PARAM_TEXT,
            60,
            4
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/licenceurl",
            get_string('licenceurl', $plugin),
            get_string('licenceurl_desc', $plugin),
            \local_lmslabs_coach\licensing\subscription::DEFAULT_URL,
            PARAM_URL
        ));
        // LMS Labs Site ID and API key, only when LMS Labs Central Config (local_aiconfig) does not provide them.
        $settings->add(new admin_setting_configtext(
            "$plugin/lmslabssiteid",
            get_string('lmslabssiteid', $plugin),
            get_string('lmslabssiteid_desc', $plugin),
            '',
            PARAM_TEXT
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            "$plugin/lmslabsapikey",
            get_string('lmslabsapikey', $plugin),
            get_string('lmslabsapikey_desc', $plugin),
            ''
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/courses",
            get_string('courses', $plugin),
            get_string('courses_desc', $plugin),
            '',
            PARAM_SEQUENCE
        ));
        // Pick the pilot course from a searchable list rather than typing an id.
        if ($ADMIN->fulltree) {
            $courseoptions = [0 => get_string('pilotcourse_none', $plugin)] + array_map(
                'format_string',
                $DB->get_records_select_menu('course', 'id <> ?', [SITEID], 'fullname', 'id, fullname', 0, 2000)
            );
        } else {
            $courseoptions = [0 => ''];
        }
        $settings->add(new admin_setting_configselect_autocomplete(
            "$plugin/pilotcourseid",
            get_string('pilotcourseid', $plugin),
            get_string('pilotcourseid_desc', $plugin),
            0,
            $courseoptions
        ));

        // Learners bring their own AI app: no site AI key or enterprise AI licence needed for them.
        $settings->add(new admin_setting_heading(
            "$plugin/ownaiheading",
            get_string('ownaiheading', $plugin),
            get_string('ownaiheading_desc', $plugin)
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/learnerai",
            get_string('learnerai', $plugin),
            get_string('learnerai_desc', $plugin),
            1
        ));
        $settings->add(new admin_setting_configmulticheckbox(
            "$plugin/learnerapps",
            get_string('learnerapps', $plugin),
            get_string('learnerapps_desc', $plugin),
            ['claude' => 1, 'chatgpt' => 1],
            [
                'claude' => get_string('learnerapps_claude', $plugin),
                'chatgpt' => get_string('learnerapps_chatgpt', $plugin),
                'other' => get_string('learnerapps_other', $plugin),
            ]
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/connectorurl",
            get_string('connectorurl', $plugin),
            get_string('connectorurl_desc', $plugin),
            '',
            PARAM_URL
        ));

        // Claude.
        $settings->add(new admin_setting_heading(
            "$plugin/aiheading",
            get_string('aiheading', $plugin),
            get_string('aiheading_desc', $plugin)
        ));
        $settings->add(new admin_setting_configselect(
            "$plugin/aisource",
            get_string('aisource', $plugin),
            get_string('aisource_desc', $plugin),
            'auto',
            [
                'auto' => get_string('aisource_auto', $plugin),
                'core' => get_string('aisource_core', $plugin),
                'sitekey' => get_string('aisource_sitekey', $plugin),
                'credits' => get_string('aisource_credits', $plugin),
            ]
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            "$plugin/apikey",
            get_string('apikey', $plugin),
            get_string('apikey_desc', $plugin),
            ''
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/model",
            get_string('model', $plugin),
            get_string('model_desc', $plugin),
            'claude-opus-5-5',
            PARAM_ALPHANUMEXT
        ));
        $settings->add(new admin_setting_configselect(
            "$plugin/effort",
            get_string('effort', $plugin),
            get_string('effort_desc', $plugin),
            'medium',
            ['low' => 'low', 'medium' => 'medium', 'high' => 'high']
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/fallbacks",
            get_string('fallbacks', $plugin),
            get_string('fallbacks_desc', $plugin),
            1
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/learnwithai",
            get_string('learnwithai', $plugin),
            get_string('learnwithai_desc', $plugin),
            1
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/dailymessages",
            get_string('dailymessages', $plugin),
            get_string('dailymessages_desc', $plugin),
            40,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/dailytokens",
            get_string('dailytokens', $plugin),
            get_string('dailytokens_desc', $plugin),
            400000,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/gatewayurl",
            get_string('gatewayurl', $plugin),
            get_string('gatewayurl_desc', $plugin),
            \local_lmslabs_coach\local\cloud::gateway_url(),
            PARAM_URL
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/claudeurl",
            get_string('claudeurl', $plugin),
            get_string('claudeurl_desc', $plugin),
            'https://claude.ai/new',
            PARAM_URL
        ));

        // EU AI Act.
        $settings->add(new admin_setting_heading(
            "$plugin/aiactheading",
            get_string('aiactheading', $plugin),
            get_string('aiactheading_desc', $plugin)
        ));
        $settings->add(new \local_lmslabs_coach\admin\setting_aiact_panel("$plugin/aiactpanel"));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/aipaused",
            get_string('aipaused', $plugin),
            get_string('aipaused_desc', $plugin),
            0
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/aiactcontact",
            get_string('aiactcontact', $plugin),
            get_string('aiactcontact_desc', $plugin),
            '',
            PARAM_TEXT
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/aipolicyurl",
            get_string('aipolicyurl', $plugin),
            get_string('aipolicyurl_desc', $plugin),
            '',
            PARAM_URL
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/reportsenabled",
            get_string('reportsenabled', $plugin),
            get_string('reportsenabled_desc', $plugin),
            1
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/reportretentiondays",
            get_string('reportretentiondays', $plugin),
            get_string('reportretentiondays_desc', $plugin),
            365,
            PARAM_INT
        ));

        // Connector and nudges.
        $settings->add(new admin_setting_heading(
            "$plugin/connectorheading",
            get_string('connectorheading', $plugin),
            get_string('connectorheading_desc', $plugin)
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/oauthredirecthosts",
            get_string('oauthredirecthosts', $plugin),
            get_string('oauthredirecthosts_desc', $plugin),
            '',
            PARAM_TEXT
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/oauthloopback",
            get_string('oauthloopback', $plugin),
            get_string('oauthloopback_desc', $plugin),
            0
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/webhookurl",
            get_string('webhookurl', $plugin),
            get_string('webhookurl_desc', $plugin),
            '',
            PARAM_URL
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            "$plugin/webhooksecret",
            get_string('webhooksecret', $plugin),
            get_string('webhooksecret_desc', $plugin),
            ''
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            "$plugin/nudgetoken",
            get_string('nudgetoken', $plugin),
            get_string('nudgetoken_desc', $plugin),
            ''
        ));
        $settings->add(new admin_setting_configcheckbox(
            "$plugin/nudgesdefault",
            get_string('nudgesdefault', $plugin),
            get_string('nudgesdefault_desc', $plugin),
            1
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/usageurl",
            get_string('usageurl', $plugin),
            get_string('usageurl_desc', $plugin),
            \local_lmslabs_coach\local\cloud::usage_url(),
            PARAM_URL
        ));

        // LMS Labs plugins.
        $discovered = \local_lmslabs_coach\coach\registry::discover();
        $settings->add(new admin_setting_heading(
            "$plugin/providersheading",
            get_string('providersheading', $plugin),
            get_string('providersheading_desc', $plugin, $discovered ? implode(', ', array_keys($discovered))
            : get_string('none'))
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/providers",
            get_string('providers', $plugin),
            get_string('providers_desc', $plugin),
            '',
            PARAM_TEXT
        ));

        // Learning outcomes.
        $settings->add(new admin_setting_heading(
            "$plugin/outcomesheading",
            get_string('outcomesheading', $plugin),
            get_string('outcomesheading_desc', $plugin)
        ));
        $settings->add(new admin_setting_configselect(
            "$plugin/outcomemetrule",
            get_string('outcomemetrule', $plugin),
            get_string('outcomemetrule_desc', $plugin),
            'upperhalf',
            [
                'upperhalf' => get_string('outcomemetrule_upperhalf', $plugin),
                'top' => get_string('outcomemetrule_top', $plugin),
            ]
        ));

        // Manager compliance.
        $settings->add(new admin_setting_heading("$plugin/complianceheading", get_string('complianceheading', $plugin), ''));
        $settings->add(new admin_setting_configtext(
            "$plugin/complianceteamfield",
            get_string('complianceteamfield', $plugin),
            get_string('complianceteamfield_desc', $plugin),
            'department',
            PARAM_ALPHANUMEXT
        ));
        $settings->add(new admin_setting_configtext(
            "$plugin/compliancevaliditymonths",
            get_string('compliancevaliditymonths', $plugin),
            get_string('compliancevaliditymonths_desc', $plugin),
            0,
            PARAM_INT
        ));

        // Look.
        $settings->add(new admin_setting_heading("$plugin/brandheading", get_string('brandheading', $plugin), ''));
        $settings->add(new admin_setting_configcolourpicker(
            "$plugin/accent",
            get_string('accent', $plugin),
            get_string('accent_desc', $plugin),
            ''
        ));
        $settings->add(new admin_setting_configselect(
            "$plugin/appearance",
            get_string('appearance', $plugin),
            get_string('appearance_desc', $plugin),
            'moodle',
            [
                'moodle' => get_string('appearance_moodle', $plugin),
                'device' => get_string('appearance_device', $plugin),
            ]
        ));
    }
    $settings = null;
}
