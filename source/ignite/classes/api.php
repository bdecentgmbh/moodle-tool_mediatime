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

use mediatimesrc_ignite\form\edit_resource;
use moodle_exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use stdClass;
use stored_file;

/**
 * Ignite API client
 *
 * @copyright  2025 bdecent gmbh <https://bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @package mediatimesrc_ignite
 */
class api {
    /** @var $apikey Ignite apikey */
    protected ?string $apikey = null;

    /** @var $client GuzzleHttp client */
    protected ?Client $client = null;

    /**
     * Constructor
     */
    public function __construct() {
        global $DB, $USER;

        if (!$this->apikey = get_config('mediatimesrc_ignite', 'apikey')) {
            throw new moodle_exception('credentialsnotconfigured');
        }

        $this->client = new Client();
    }

    /**
     * Submit request to Ignite cloud
     *
     * @param string $endpoint
     * @param ?array $params Options for request
     * @param string $method HTTP method to use
     * @return mixed
     */
    public function request($endpoint, $params = [], $method = 'GET') {
        $headers = [
            "Authorization" => "Bearer $this->apikey",
            "Content-type" => "application/json",
        ];

        if (empty($params)) {
            $options = ['headers' => $headers];
        } else {
            $options = [
                'body' => json_encode($params),
                'headers' => $headers,
            ];
        }
        try {
            $response = $this->client->request($method, "https://app.ignitevideo.cloud/api$endpoint", $options);
        } catch (RequestException $e) {
            return null;
        }
        return json_decode($response->getBody(), false);
    }

    /**
     * Put stored file to S3 url
     *
     * @param string $fullpath Path to file
     * @param stdClass $data Form data
     * @return stdClass
     */
    public function put_file($fullpath, $data) {
        $params = [
            'categories' => $data->categories ?? array_filter(explode(
                ',',
                (string) get_config('mediatimesrc_ignite', 'categories')
            )),
            'description' => $data->description,
            'title' => $data->title ?: $data->name,
            'visibility' => 'public',
            'tags' => $data->ignitetags ?? [],
        ];
        if ($data->subtitlelanguage) {
            $params['autoTranscribe'] = true;
            $params['language'] = edit_resource::supported_code($data->subtitlelanguage);
        }
        $result = $this->request('/videos/upload', $params, 'PUT');

        try {
            $this->client->request('PUT', $result->signedUrl, [
                'body' => fopen($fullpath, 'r'),
            ]);
        } catch (RequestException $e) {
            return null;
        }

        return $this->request("/videos/$result->videoId");
    }

    /**
     * Return menu options for categories
     *
     * @param array[string] $rawcategories Categories for resource from form
     * @return array[string]
     */
    public static function categories_menu($rawcategories) {
        $categories = [];
        try {
            $api = new self();
        } catch (moodle_exception $e) {
            return $categories;
        }
        foreach ($rawcategories as $category) {
            if (!empty($category) && $result = $api->request("/categories/$category")) {
                $categories[$category] = $result->title;
            }
        }

        return $categories;
    }

    /**
     * Create missing categories
     *
     * @param array[string] $rawcategories Categories for resource from form
     * @return array[string]
     */
    public function create_categories($rawcategories) {
        $categories = [];
        foreach ($rawcategories as $category) {
            if ($result = $this->request("/categories/$category")) {
                $categories[] = $category;
            } else if (has_capability('mediatimesrc/ignite:manage', \context_system::instance())) {
                $result = $this->request('/categories', [
                    'slug' => $category,
                    'title' => $category,
                ], 'POST');
                $categories[] = $result->doc->id;
            }
        }

        return $categories;
    }

    /**
     * Create missing tags
     *
     * @param array[string] $rawtags Tags for resource from form
     * @return array[string]
     */
    public function create_tags($rawtags) {
        $tags = [];
        foreach ($rawtags as $tag) {
            if ($result = $this->request("/tags/$tag")) {
                $tags[] = $tag;
            } else if (has_capability('mediatimesrc/ignite:manage', \context_system::instance())) {
                $result = $this->request('/tags', [
                    'slug' => $tag,
                    'title' => $tag,
                ], 'POST');
                $tags[] = $result->doc->id;
            }
        }

        return $tags;
    }
}
