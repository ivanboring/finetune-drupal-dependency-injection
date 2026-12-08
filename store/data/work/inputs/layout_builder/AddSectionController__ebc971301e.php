<?php

namespace Drupal\layout_builder\Controller;

use Drupal\Core\Ajax\AjaxHelperTrait;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionStorageInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Defines a controller to add a new section.
 *
 * @internal
 *   Controller classes are internal.
 */
class AddSectionController
{
    use AjaxHelperTrait;
    use LayoutRebuildTrait;
    /**
     * Adds the new section.
     *
     * @param \Drupal\layout_builder\SectionStorageInterface $section_storage
     *   The section storage.
     * @param int $delta
     *   The delta of the section to splice.
     * @param string $plugin_id
     *   The plugin ID of the layout to add.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     *   The controller response.
     */
    public function build(SectionStorageInterface $section_storage, int $delta, $plugin_id) {
      $section_storage->insertSection($delta, new Section($plugin_id));
  
      \Drupal::service('layout_builder.tempstore_repository')->set($section_storage);
  
      if ($this->isAjax()) {
        return $this->rebuildAndClose($section_storage);
      }
      else {
        $url = $section_storage->getLayoutBuilderUrl();
        return new RedirectResponse($url->setAbsolute()->toString());
      }
    }
}
