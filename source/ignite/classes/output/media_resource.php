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

namespace mediatimesrc_ignite\output;

defined('MOODLE_INTERNAL') || die();

require_once("$CFG->libdir/resourcelib.php");

use moodle_url;
use stdClass;
use renderable;
use renderer_base;
use templatable;

/**
 * Display a resource in the media library
 *
 * @package    mediatimesrc_ignite
 * @copyright  2025 bdecent gmbh <https://bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class media_resource implements renderable, templatable {
    /** @var $context Context */
    protected $context = null;

    /** @var ?stdClass $content Media Time content object */
    protected $content;

    /** @var ?stdClass $record Media Time resource record */
    protected $record;

    /** @var ?stdClass $igniteurl Streamio url for resource */
    protected $igniteurl;

    /** @var ?stdClass $videourl Video url for resource */
    protected $videourl;

    /**
     * Constructor
     *
     * @param stdClass $record Media Time resource record
     */
    public function __construct(stdClass $record) {
        global $DB;

        $this->record = $record;
        $this->context = \context::instance_by_id($record->contextid);
        $this->content = json_decode($record->content ?? '{}') ?? new stdClass();
        $this->content->description = shorten_text($this->content->description ?? '', 300);
        if (
            !empty($this->content->id)
            && empty($this->content->src->thumbnailUrl)
            && ($this->record->timecreated + HOURSECS > time())
        ) {
            $api = new \mediatimesrc_ignite\api();
            $video = $api->request("/videos/" . $this->content->id);
            if (!empty($video->src->thumbnailUrl)) {
                $video->name = $this->content->name;
                $this->record->content = json_encode($video);
                $DB->update_record('tool_mediatime', $this->record);
            }
        }
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output) {
        global $DB, $USER;
        $videourl = $this->video_url($output);
        $editurl = new moodle_url('/admin/tool/mediatime/index.php', [
            'edit' => $this->record->id,
            'sesskey' => sesskey(),
        ]);
        $moveurl = new moodle_url('/admin/tool/mediatime/index.php', [
            'action' => 'move',
            'id' => $this->record->id,
            'sesskey' => sesskey(),
        ]);
        $removeurl = new moodle_url('/admin/tool/mediatime/index.php', [
            'delete' => $this->record->id,
            'sesskey' => sesskey(),
        ]);
        $playerurl = preg_replace('/(.*)\/videos\/([a-h\d]*).*/', '$1/player/index.html?id=$2', $videourl);

        $content = [
            'chapters' => $this->chapters_url(),
            'elementid' => 'video-' . uniqid(),
            'instance' => json_encode([
                'vimeo_url' => $videourl,
                'controls' => true,
                'responsive' => true,
                'playsinline' => false,
                'autoplay' => false,
                'option_loop' => false,
                'muted' => true,
                'type' => resourcelib_guess_url_mimetype($videourl),
            ]),
            'poster' => $this->image_url($output),
            'src' => $playerurl,
            'texttracks' => $this->texttracks(),
            'videourl' => $videourl,
        ] + (array) $this->content;

        return [
            'canedit' => has_capability('tool/mediatime:manage', $this->context) || ($USER->id == $this->record->usermodified),
            'editurl' => $editurl->out(false),
            'id' => $this->record->id,
            'libraryhome' => new moodle_url('/admin/tool/mediatime/index.php', ['contextid' => $this->record->contextid]),
            'viewlibrary' => has_capability('tool/mediatime:view', $this->context),
            'name' => $this->record->name,
            'moveurl' => $moveurl->out(false),
            'removeurl' => $removeurl->out(false),
            'resource' => $this->content,
            'video' => $output->render_from_template('mediatimesrc_ignite/video', $content),
        ];
    }

    /**
     * Return url for poster image
     *
     * @param \renderer_base $output
     * @return string url
     */
    public function image_url(renderer_base $output) {
        return json_decode($this->record->content)->src->thumbnailUrl ?? $output->image_url('f/video', 'core')->out();
    }

    /**
     * Return url for video content
     *
     * @param \renderer_base $output
     * @return string url
     */
    public function video_url($output) {
        $this->videourl = '';

        return json_decode($this->record->content)->src->abr->url ?? '';
    }

    /**
     * Return video file content
     *
     * @param \renderer_base $output
     * @return string url
     */
    public function video_file_content($output) {
        $ch = curl_init($this->video_url($output));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);

        curl_close($ch);

        return $response;
    }

    /**
     * Return resource title
     *
     * @return string
     */
    public function get_title() {
        return json_decode($this->record->content)->title ?? $this->record->name;
    }

    /**
     * Get chapters file vtt file content
     */
    public function chapters() {
        if (!$chapters = $this->content->chapters) {
            return '';
        }
        $lines = ['WEBVTT'];
        $endings = array_values(array_column($chapters, 'timestamp'));
        array_shift($endings);
        $duration = $this->content->duration;
        array_push($endings, sprintf(
            '%02d:%02d:%02.0f',
            floor($duration / HOURSECS),
            floor($duration / 60) % 60,
            fmod($duration, 60)
        ));
        foreach ($chapters as $key => $chapter) {
            $lines[] = '';
            $lines[] = "{$chapter->timestamp}.000 --> {$endings[$key]}.000";
            $lines[] = $chapter->title;
        }
        return implode("\n", $lines);
    }

    /**
     * Get url for chapters of resource
     */
    public function chapters_url(): string {
        if (!$chapters = $this->content->chapters ?? '') {
            return '';
        }
        $url = moodle_url::make_pluginfile_url(
            $this->record->contextid,
            'mediatimesrc_ignite',
            'chapters',
            $this->record->id,
            '/',
            'chapters.vtt'
        );

        return $url->out();
    }

    /**
     * Get text tracks for resource
     */
    public function texttracks(): array {
        $texttracks = (array)($this->content->texttracks ?? []);

        if ($url = $this->chapters_url()) {
            array_push($texttracks, (object)[
                'type' => 'chapters',
                'url' => $url,
            ]);
        }

        return $texttracks;
    }

    /**
     * Get number of text tracks for resource
     *
     * @return int
     */
    public function texttrack_count(): int {
        return count($this->texttracks());
    }

    /**
     * Return array with text track draft file area ids and types
     *
     * @return array[array]
     */
    public function texttrack_files(): array {
        global $DB, $USER;

        $texttracks = [];
        $fs = get_file_storage();
        $languages = \get_string_manager()->get_list_of_translations();

        $api = new \mediatimesrc_ignite\api();
        if ($video = $api->request("/videos/" . $this->content->id)) {
            $video->name = $this->content->name;
            $this->record->content = json_encode($video);
            $DB->update_record('tool_mediatime', $this->record);
        }

        foreach ($this->texttracks() as $key => $texttrack) {
            $langparts = explode('-', $texttrack->language ?? '');
            if (!empty($langparts[1])) {
                $langparts[1] = strtoupper($langparts[1]);
            }
            if (key_exists(implode('_', $langparts), $languages)) {
                $srclang = implode('_', $langparts);
            } else if (key_exists($langparts[0], $languages)) {
                $srclang = $langparts[0];
            } else {
                $srclang = '';
            }
            $fileinfo = [
                'contextid' => \context_user::instance($USER->id)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => file_get_unused_draft_itemid(),
                'filepath' => '/',
                'filename' => 'chapters.vtt',
            ];
            if ($texttrack->type == 'chapters') {
                $fs->create_file_from_string($fileinfo, $this->chapters());
            } else {
                $path = explode('/', $texttrack->url);
                $fileinfo['filename'] = end($path);
                $fs->create_file_from_string($fileinfo, file_get_contents($texttrack->url));
            }
            $texttracks[] = [
                'texttrack' => $fileinfo['itemid'],
                'type' => $texttrack->type,
                'srclang' => $srclang,
            ];
        }

        return $texttracks;
    }
}
