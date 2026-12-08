<?php

namespace Drupal\update;

use Drupal\Component\Utility\Crypt;

/**
 * Process project update information.
 */
class UpdateProcessor implements UpdateProcessorInterface {

  /**
   * The UpdateFetcher service.
   *
   * @var \Drupal\update\UpdateFetcherInterface
   */
  protected $updateFetcher;

  /**
   * Array of release history URLs that we have failed to fetch.
   *
   * @var array
   */
  protected $failed;

  /**
   * The queue for fetching release history data.
   */
  protected array $fetchTasks;

  /**
   * Constructs an UpdateProcessor.
   *
   * @param \Drupal\update\UpdateFetcherInterface $update_fetcher
   *   The update fetcher service.
   */
  public function __construct(
    UpdateFetcherInterface $update_fetcher,
  ) {
    $this->updateFetcher = $update_fetcher;
    $this->fetchTasks = [];
    $this->failed = [];
  }

  /**
   * {@inheritdoc}
   */
  public function createFetchTask($project) {
    if (empty($this->fetchTasks)) {
      $this->fetchTasks = \Drupal::service('keyvalue')->get('update_fetch_task')->getAll();
    }
    if (empty($this->fetchTasks[$project['name']])) {
      \Drupal::service('queue')->get('update_fetch_tasks')->createItem($project);
      \Drupal::service('keyvalue')->get('update_fetch_task')->set($project['name'], $project);
      $this->fetchTasks[$project['name']] = \Drupal::time()->getRequestTime();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function fetchData() {
    $end = time() + \Drupal::service('config.factory')->get('update.settings')->get('fetch.timeout');
    if (\Drupal::service('queue')->get('update_fetch_tasks')->numberOfItems()) {
      // Delete any stored project data as that needs refreshing when
      // update_calculate_project_data() is called.
      \Drupal::service('keyvalue.expirable')->get('update')->delete('update_project_data');
    }
    while (time() < $end && ($item = \Drupal::service('queue')->get('update_fetch_tasks')->claimItem())) {
      $this->processFetchTask($item->data);
      \Drupal::service('queue')->get('update_fetch_tasks')->deleteItem($item);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function processFetchTask($project) {
    global $base_url;

    // This can be in the middle of a long-running batch.
    $request_time_difference = \Drupal::time()->getCurrentTime() - \Drupal::time()->getRequestTime();
    if (empty($this->failed)) {
      // If we have valid data about release history XML servers that we have
      // failed to fetch from on previous attempts, load that.
      $this->failed = \Drupal::service('keyvalue.expirable')->get('update')->get('fetch_failures');
    }

    $max_fetch_attempts = \Drupal::service('config.factory')->get('update.settings')->get('fetch.max_attempts');

    $success = FALSE;
    $available = [];
    $site_key = Crypt::hmacBase64($base_url, \Drupal::service('private_key')->get());
    $fetch_url_base = $this->updateFetcher->getFetchBaseUrl($project);
    $project_name = $project['name'];

    if (empty($this->failed[$fetch_url_base]) || $this->failed[$fetch_url_base] < $max_fetch_attempts) {
      $data = $this->updateFetcher->fetchProjectData($project, $site_key);
    }
    if (!empty($data)) {
      $available = $this->parseXml($data);
      // @todo Purge release data we don't need. See
      //   https://www.drupal.org/node/238950.
      if (!empty($available)) {
        // Only if we fetched and parsed something sane do we return success.
        $success = TRUE;
      }
    }
    else {
      $available['project_status'] = 'not-fetched';
      if (empty($this->failed[$fetch_url_base])) {
        $this->failed[$fetch_url_base] = 1;
      }
      else {
        $this->failed[$fetch_url_base]++;
      }
    }

    $frequency = \Drupal::service('config.factory')->get('update.settings')->get('check.interval_days');
    $available['last_fetch'] = \Drupal::time()->getRequestTime() + $request_time_difference;
    \Drupal::service('keyvalue.expirable')->get('update_available_releases')->setWithExpire($project_name, $available, $request_time_difference + (60 * 60 * 24 * $frequency));

    // Stash the $this->failed data back in the DB for the next 5 minutes.
    \Drupal::service('keyvalue.expirable')->get('update')->setWithExpire('fetch_failures', $this->failed, $request_time_difference + (60 * 5));

    // Whether this worked or not, we did just (try to) check for updates.
    \Drupal::state()->set('update.last_check', \Drupal::time()->getRequestTime() + $request_time_difference);

    // Now that we processed the fetch task for this project, clear out the
    // record for this task so we're willing to fetch again.
    \Drupal::service('keyvalue')->get('update_fetch_task')->delete($project_name);

    return $success;
  }

  /**
   * Parses the XML of the Drupal release history info files.
   *
   * @param string $raw_xml
   *   A raw XML string of available release data for a given project.
   *
   * @return array
   *   Array of parsed data about releases for a given project, or NULL if there
   *   was an error parsing the string.
   */
  protected function parseXml($raw_xml) {
    try {
      $xml = new \SimpleXMLElement($raw_xml);
    }
    catch (\Exception) {
      // SimpleXMLElement::__construct produces an E_WARNING error message for
      // each error found in the XML data and throws an exception if errors
      // were detected. Catch any exception and return failure (NULL).
      return NULL;
    }
    // If there is no valid project data, the XML is invalid, so return failure.
    if (!isset($xml->short_name)) {
      return NULL;
    }
    $data = [];
    foreach ($xml as $k => $v) {
      $data[$k] = (string) $v;
    }
    $data['releases'] = [];
    if (isset($xml->releases)) {
      foreach ($xml->releases->children() as $release) {
        $version = (string) $release->version;
        $data['releases'][$version] = [];
        foreach ($release->children() as $k => $v) {
          $data['releases'][$version][$k] = (string) $v;
        }
        $data['releases'][$version]['terms'] = [];
        if ($release->terms) {
          foreach ($release->terms->children() as $term) {
            if (!isset($data['releases'][$version]['terms'][(string) $term->name])) {
              $data['releases'][$version]['terms'][(string) $term->name] = [];
            }
            $data['releases'][$version]['terms'][(string) $term->name][] = (string) $term->value;
          }
        }
      }
    }
    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function numberOfQueueItems() {
    return \Drupal::service('queue')->get('update_fetch_tasks')->numberOfItems();
  }

  /**
   * {@inheritdoc}
   */
  public function claimQueueItem() {
    return \Drupal::service('queue')->get('update_fetch_tasks')->claimItem();
  }

  /**
   * {@inheritdoc}
   */
  public function deleteQueueItem($item) {
    return \Drupal::service('queue')->get('update_fetch_tasks')->deleteItem($item);
  }

}
