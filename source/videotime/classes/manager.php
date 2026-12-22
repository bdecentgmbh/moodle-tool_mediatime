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
 * Manage Video Time resource files
 *
 * @package    mediatimesrc_videotime
 * @copyright  2024 bdecent gmbh <https://bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mediatimesrc_videotime;

use context;
use core_tag_tag;
use moodle_exception;
use moodle_url;
use moodleform;
use renderable;
use renderer_base;
use stdClass;
use templatable;
use tool_mediatime\hook\after_resource_moved;

/**
 * Manage Video Time resource files
 *
 * @copyright  2024 bdecent gmbh <https://bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manager implements renderable, templatable {
    /** @var $content Cached content object */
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

        $this->record = $record;
        if ($record) {
            $this->content = json_decode($record->content);
            $this->context = \context::instance_by_id($record->contextid);
        } else {
            $this->context = \context::instance_by_id(optional_param('contextid', SYSCONTEXTID, PARAM_INT));
        }

        if ($delete = optional_param('delete', null, PARAM_INT)) {
            $this->form = new form\delete_resource((new moodle_url('/admin/tool/mediatime', [
                'contextid' => optional_param('contextid', $this->record->id, PARAM_INT),
            ]))->out(), (array)$this->record, 'GET');
            if ($this->record->usermodified != $USER->id) {
                require_capability('tool/mediatime:manage', $this->context);
            }
            $this->form->set_data(['delete' => $delete]);
        } else {
            $this->form = new form\edit_resource();
            $this->form->set_data(['contextid' => optional_param('contextid', SYSCONTEXTID, PARAM_INT)]);
        }

        $maxbytes = get_config('mediatimesrc_videotime', 'maxbytes');
        if ($edit = optional_param('edit', null, PARAM_INT)) {
            $draftitemid = file_get_submitted_draft_itemid('videofile');
            file_prepare_draft_area(
                $draftitemid,
                $this->context->id,
                'mediatimesrc_videotime',
                'videofile',
                $edit,
                [
                    'subdirs' => 0,
                    'maxbytes' => $maxbytes,
                    'maxfiles' => 1,
                ]
            );
            $this->content->videofile = $draftitemid;

            $draftitemid = file_get_submitted_draft_itemid('posterimage');
            file_prepare_draft_area(
                $draftitemid,
                $this->context->id,
                'mediatimesrc_videotime',
                'posterimage',
                $edit,
                [
                    'subdirs' => 0,
                    'maxbytes' => $maxbytes,
                    'maxfiles' => 1,
                ]
            );
            $this->content->posterimage = $draftitemid;

            $this->content->tags = core_tag_tag::get_item_tags_array('tool_mediatime', 'tool_mediatime', $edit);

            $this->form->set_data([
                'edit' => $edit,
            ] + (array)$this->content);
        }
        if ($this->form->is_cancelled()) {
            $redirect = new moodle_url('/admin/tool/mediatime/index.php', [
                'contextid' => $this->context->id,
            ]);
            redirect($redirect);
        } else if (
            optional_param('delete', null, PARAM_INT)
            && ($data = $this->form->get_data())
        ) {
            require_sesskey();
            $this->delete_resource();

            $redirect = new moodle_url('/admin/tool/mediatime/index.php', ['contextid' => $this->record->contextid]);
            redirect($redirect);
        } else if ($data = $this->form->get_data()) {
            require_sesskey();
            $clock = \core\di::get(\core\clock::class);
            $data->timemodified = $clock->time();
            $data->usermodified = $USER->id;

            if (empty($data->edit)) {
                $data->timecreated = $data->timemodified;
                $data->content = json_encode($data);
                if (
                    $this->context instanceof \context_course
                    && ($course = get_course($this->context->instanceid))
                    && $groupmode = groups_get_course_groupmode($course)
                ) {
                    $data->groupid = groups_get_course_group($course);
                } else {
                    $data->groupid = 0;
                }
                $data->id = $DB->insert_record('tool_mediatime', $data);
                $event = \mediatimesrc_videotime\event\resource_created::create_from_record($data);
                $event->trigger();
                $data->edit = $data->id;
            } else {
                $data->id = $data->edit;
                $data->contextid = $record->contextid;
                $data->content = json_encode($data);
                $DB->update_record('tool_mediatime', $data);

                $event = \mediatimesrc_videotime\event\resource_updated::create_from_record($this->record);
                $event->trigger();
            }

            file_save_draft_area_files(
                $data->videofile,
                $this->context->id,
                'mediatimesrc_videotime',
                'videofile',
                $data->edit,
                [
                    'subdirs' => 0,
                    'maxbytes' => $maxbytes,
                    'maxfiles' => 1,
                ]
            );

            file_save_draft_area_files(
                $data->posterimage,
                $this->context->id,
                'mediatimesrc_videotime',
                'posterimage',
                $data->edit,
                [
                    'subdirs' => 0,
                    'maxbytes' => $maxbytes,
                    'maxfiles' => 1,
                ]
            );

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
        }
        return [
            'form' => $this->form->render(),
        ];
    }

    /**
     * Delete resource
     */
    public function delete_resource() {
        global $DB;

        $fs = get_file_storage();

        foreach ($fs->get_area_files($this->context->id, 'mediatimesrc_videotime', 'videofile', $this->record->id) as $file) {
            $file->delete();
        }

        foreach ($fs->get_area_files($this->context->id, 'mediatimesrc_videotime', 'posterimage', $this->record->id) as $file) {
            $file->delete();
        }

        $DB->delete_records('tool_mediatime', [
            'id' => $this->record->id,
        ]);

        $event = \mediatimesrc_videotime\event\resource_deleted::create_from_record($this->record);

        $event->trigger();
    }

    /**
     * Handle moved resource
     *
     * @param after_resource_moved $hook Hook
     */
    public static function after_resource_moved(after_resource_moved $hook) {
        $record = $hook->get_record();

        if ($record->source != 'videotime') {
            return;
        }

        $context = $hook->get_context();
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'mediatimesrc_videotime', 'videofile', $record->id);
        $files += $fs->get_area_files($context->id, 'mediatimesrc_videotime', 'posterimage', $record->id);
        foreach ($files as $file) {
            if (!$file->is_directory()) {
                $fileinfo = [
                    'contextid' => $record->contextid,
                    'filename' => $file->get_filename(),
                    'filearea' => $file->get_filearea(),
                    'itemid' => $file->get_itemid(),
                ];
                $fs->create_file_from_storedfile($fileinfo, $file);
                $file->delete();
            }
        }
    }
}
