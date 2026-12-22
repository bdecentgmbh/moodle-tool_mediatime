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

namespace mediatimesrc_ignite;

use context;
use context_system;
use core_tag_tag;
use moodle_exception;
use moodle_url;
use moodleform;
use renderable;
use renderer_base;
use stdClass;
use templatable;
use mod_videotime\hook\dndupload_handle;
use mod_videotime\hook\dndupload_register;

/**
 * Manage Ignite source files
 *
 * @package    mediatimesrc_ignite
 * @copyright  2025 bdecent gmbh <https://bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manager implements renderable, templatable {
    /** @var $api Streamio API instance */
    protected ?api $api = null;

    /** @var $content Cached Streamio video record */
    protected ?stdClass $content = null;

    /** @var $context Context */
    protected ?context $context = null;

    /** @var $record Media time record for resource */
    protected ?stdClass $record = null;

    /** @var $form Editing form */
    protected ?moodleform $form = null;

    /**
     * Constructor
     *
     * @param ?stdClass $record Media time record for resource
     */
    public function __construct($record = null) {
        global $DB, $USER;

        $this->api = new api();

        $this->record = $record;

        $clock = \core\di::get(\core\clock::class);

        if ($record) {
            $this->content = json_decode($record->content ?? '{}');
            $this->context = \context::instance_by_id($record->contextid);
            $record->sync = $DB->record_exists('mediatimesrc_ignite', ['resourceid' => $record->id]);
        } else {
            $this->context = \context::instance_by_id(optional_param('contextid', SYSCONTEXTID, PARAM_INT));
        }

        if ($delete = optional_param('delete', null, PARAM_INT)) {
            $this->form = new form\delete_resource((new moodle_url('/admin/tool/mediatime', [
                'contextid' => optional_param('contextid', $this->record->contextid, PARAM_INT),
                'name' => s($this->record->name),
                'sync' => !empty($this->record->sync),
            ]))->out(), (array)$this->record, 'GET');
            require_capability('tool/mediatime:manage', $this->context);
            if (
                ($delete == 2)
                && !has_capability('mediatimesrc/ignite:upload', \context_system::instance())
            ) {
                require_capability('mediatimesrc/ignite:upload', $this->context);
            }
            $this->form->set_data([
                'contextid' => $this->context->id,
                'delete' => $delete,
            ]);
        } else {
            $this->form = new form\edit_resource(null, ['record' => $this->record]);
            if (optional_param('edit', null, PARAM_INT)) {
                require_capability('tool/mediatime:manage', $this->context);
            }
            $this->form->set_data([
                'contextid' => $this->context->id,
            ]);
        }

        if ($record) {
            $this->content = json_decode($record->content);
        }

        if ($edit = optional_param('edit', null, PARAM_INT)) {
            $this->content->tags = core_tag_tag::get_item_tags_array('tool_mediatime', 'tool_mediatime', $edit);

            $this->form->set_data([
                'edit' => $edit,
                'ignitetags' => array_column($this->content->tags, 'id'),
                'categories' => array_column(
                    $this->content->categories ?? explode(',', get_config('mediatimesrc_ignite', 'categories')),
                    'id'
                ),
            ] + (array)$this->content);
        }
        if ($this->form->is_cancelled()) {
            $redirect = new moodle_url('/admin/tool/mediatime/index.php', [
                'contextid' => optional_param('contextid', $this->context->id, PARAM_INT),
            ]);
            redirect($redirect);
        } else if (
            optional_param('delete', null, PARAM_INT)
            && ($data = $this->form->get_data())
        ) {
            $this->delete_resource(
                ($data->action == 2)
                && (
                    has_capability('mediatimesrc/ignite:upload', context_system::instance())
                    || !empty($this->record->sync)
                )
            );

            $redirect = new moodle_url('/admin/tool/mediatime/index.php', ['contextid' => $this->context->id]);
            redirect($redirect);
        } else if (($data = $this->form->get_data())) {
            require_sesskey();
            $data->timemodified = $clock->time();
            $data->usermodified = $USER->id;

            if (empty($data->edit)) {
                if (!empty($data->file)) {
                    $video = $this->api->request("/videos/$data->file");
                } else if (empty($this->form->get_new_filename('videofile'))) {
                    return;
                } else {
                    $tempdir = make_request_directory();
                    $fullpath = $tempdir . '/' . $this->form->get_new_filename('videofile');
                    $this->form->save_file('videofile', $fullpath);
                    $data->ignitetags = $this->api->create_tags($data->ignitetags);
                    $video = $this->api->put_file($fullpath, $data);
                }
                $video->name = $data->name;
                $data->content = json_encode($video);
                $data->timecreated = $data->timemodified;
                if (
                    $this->context instanceof \context_course
                    && ($course = get_course($this->context->instanceid))
                    && ($groupmode = groups_get_course_groupmode($course))
                    && !groups_is_member($data->groupid)
                ) {
                    require_capability('moodle/site:accessallgroups', $this->context);
                }
                $data->id = $DB->insert_record('tool_mediatime', $data);
                if (empty($data->file) || !empty($data->sync)) {
                    $DB->insert_record('mediatimesrc_ignite', [
                        'resourceid' => $data->id,
                        'igniteid' => $video->id,
                        'timecreated' => $data->timemodified,
                        'timemodified' => $data->timemodified,
                    ]);
                }
                $event = \mediatimesrc_ignite\event\resource_created::create_from_record($data);
                $event->trigger();
                $data->edit = $data->id;
            } else {
                $data->id = $data->edit;
                $data->contextid = $record->contextid;
                if (!empty($this->record->sync) && has_capability('mediatimesrc/ignite:upload', $this->context)) {
                    $tags = $this->api->create_tags($data->ignitetags);
                    $categories = $this->api->create_categories(
                        $data->categories ?? explode(',', get_config('mediatimesrc_ignite', 'categories'))
                    );
                    $result = $this->api->request("/videos/" . $this->content->id, array_intersect_key((array)$data, [
                        'description' => true,
                        'title' => true,
                    ]) + [
                        'categories' => $categories,
                        'tags' => $tags,
                    ], 'PATCH');
                }
                $video = $this->api->request("/videos/" . $this->content->id);
                $video->name = $data->name;
                $data->content = json_encode($video);
                $DB->update_record('tool_mediatime', $data);

                $event = \mediatimesrc_ignite\event\resource_updated::create_from_record($this->record);
                $event->trigger();
            }

            $this->save_file($data->edit, $video);

            $context = \context::instance_by_id($data->contextid);
            core_tag_tag::set_item_tags(
                'tool_mediatime',
                'tool_mediatime',
                $data->edit,
                $context,
                $data->tags
            );

            $redirect = new moodle_url('/admin/tool/mediatime/index.php', ['id' => $data->edit]);
            redirect($redirect);
        }
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output) {
        global $DB;

        if (optional_param('id', null, PARAM_INT)) {
            $resource = new output\media_resource($this->record);
            return [
                'resource' => $output->render($resource),
            ];
        } else if (($data = $this->form->get_data()) && $this->form->is_submitted() && $data->newfile == 1) {
            require_sesskey();
            require_capability('mediatimesrc/ignite:upload', $this->context);

            return [
                'form' => $output->render_from_template('mediatimesrc_ignite/file_upload', [
                    'categories' => htmlspecialchars(json_encode(
                        $data->categories ?? explode(',', get_config('mediatimesrc_ignite', 'categories'))
                    ), ENT_COMPAT),
                    'name' => json_encode($data->name),
                    'contextid' => $this->context->id,
                    'description' => json_encode($data->description),
                    'groupid' => $data->groupid,
                    'subtitlelanguage' => $data->subtitlelanguage,
                    'ignitetags' => htmlspecialchars(json_encode($data->ignitetags), ENT_COMPAT),
                    'tags' => htmlspecialchars(json_encode($data->tags), ENT_COMPAT),
                    'title' => json_encode($data->title ?: $data->name),
                ]),
            ];
        }
        return [
            'form' => $this->form->render(),
        ];
    }

    /**
     * Cache m3u8 file as moodle file
     *
     * @param int $id
     * @param stdClass $video
     */
    protected function save_file($id, $video) {
        // First delete stored files for content.
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $this->context->id,
            'tool_mediatime',
            'm3u8',
            $id,
            'id DESC',
            false
        );
        foreach ($files as $file) {
            $file->delete();
        }
        return;
        if ($video->transcodings) {
            $fileinfo = [
                'contextid' => optional_param('contextid', $this->context->id, PARAM_INT),
                'component' => 'tool_mediatime',
                'itemid' => $id,
                'filearea' => 'm3u8',
                'filename' => 'video.m3u8',
                'filepath' => '/',
            ];

            $ch = curl_init("https://ignite.com/api/v1/videos/$video->id/public_show.m3u8");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

            $fs->create_file_from_string(
                $fileinfo,
                curl_exec($ch)
            );

            curl_close($ch);
        }
    }

    /**
     * Delete resource
     *
     * @param bool $removeignitefile Whether to delete server resource at Ignite cloud
     */
    public function delete_resource(bool $removeignitefile = false) {
        global $DB;

        if ($removeignitefile) {
            $id = $this->content->id;
            $this->api->request("/videos/$id", [], 'DELETE');
        }

        $fs = get_file_storage();

        $DB->delete_records('mediatimesrc_ignite', [
            'resourceid' => $this->record->id,
        ]);

        $DB->delete_records('tool_mediatime', [
            'id' => $this->record->id,
        ]);

        $event = \mediatimesrc_ignite\event\resource_deleted::create_from_record($this->record);
        $event->trigger();
    }

    /**
     * Register drag and drop file upload handler
     *
     * @param dndupload_register $hook Hook
     */
    public static function dndupload_register(dndupload_register $hook): void {
        if (!get_config('mediatimesrc_ignite', 'enabled') || !get_config('mediatimesrc_ignite', 'enabledraganddrop')) {
            return;
        }

        foreach (
            [
            'avi',
            'mp4',
            'm3u8',
            'mkv',
            'oga',
            'ogg',
            'ogv',
            'webm',
            ] as $extension
        ) {
            $hook->register_handler($extension);
        }
    }

    /**
     * Handle drag and drop file upload
     *
     * @param dndupload_handle $hook Hook
     */
    public static function dndupload_handle(dndupload_handle $hook): void {
        global $CFG, $DB, $USER;

        if (!get_config('mediatimesrc_ignite', 'enabled') || !get_config('mediatimesrc_ignite', 'enabledraganddrop')) {
            return;
        }

        if ($hook->get_instanceid()) {
            return;
        }

        require_capability('mediatimesrc/ignite:upload', $hook->get_context()->get_course_context());

        $data = new stdClass();
        $data->source = 'ignite';
        $clock = \core\di::get(\core\clock::class);
        $data->timemodified = $clock->time();
        $data->usermodified = $USER->id;
        $data->timecreated = $data->timemodified;
        $data->contextid = $hook->get_context()->get_course_context()->id;
        $data->name = $hook->get_displayname();
        $data->title = $data->name;
        $data->subtitlelanguage = get_config('mediatimesrc_ignite', 'dndsubtitlelanguage');
        if ($data->subtitlelanguage == 'userpreference') {
            $data->subtitlelanguage = $USER->lang;
        }

        $fs = get_file_storage();
        foreach ($fs->get_area_files(\context_user::instance($USER->id)->id, 'user', 'draft', $hook->get_draftitemid()) as $file) {
            if (!$file->is_directory()) {
                $api = new api();
                $tempdir = make_request_directory();
                $fullpath = $tempdir . '/' . $file->get_filename();
                $file->copy_content_to($fullpath);
                $video = $api->put_file($fullpath, $data);
            }
        }

        $video->name = $data->name;
        $data->content = json_encode($video);
        $data->id = $DB->insert_record('tool_mediatime', $data);

        $DB->insert_record('mediatimesrc_ignite', [
            'resourceid' => $data->id,
            'igniteid' => $video->id,
            'timecreated' => $data->timemodified,
            'timemodified' => $data->timemodified,
        ]);
        $event = \mediatimesrc_ignite\event\resource_created::create_from_record($data);
        $event->trigger();
        $video = $api->request("/videos/$video->id");

        // Create a default videotime object to pass to videotime_add_instance()!
        $videotime = get_config('videotime');
        $videotime->intro = '';
        $videotime->introformat = FORMAT_HTML;
        $videotime->course = $hook->get_course()->id;
        $videotime->coursemodule = $hook->get_coursemodule();
        $videotime->grade = $CFG->gradepointdefault;
        $videotime->video_description = '';
        $videotime->video_description_format = FORMAT_HTML;

        $videotime->cmidnumber = '';
        $videotime->name = $hook->get_displayname();
        $videotime->reference = $hook->get_displayname();
        $videotime->mediatimeid = $data->id;

        $hook->set_instanceid(videotime_add_instance($videotime, null));
    }
}
