<?php

/**
 * Quarterly "Vivos em Jesus" (VEJ) kit rollover.
 *
 * Each quarter the four VEJ kits (Primeiros Passos, Iniciantes, Jardim de Infância,
 * Primários) get a new copy of every member post, with the quarter (and the cycle
 * year, when it changes) swapped in the title, slug and B2 download links. This
 * command does that copy.
 *
 *   wp vej-kits clone --from=A3T --to=A4T [--skip=<groups>] [--dry-run]
 *   wp vej-kits clone --from=A4T --to=B1T [--skip=<groups>] [--dry-run]
 *
 * - Target kits must already exist, titled like the source kit with the quarter and
 *   year swapped, e.g. "Iniciantes (Ano A - 4T)" -> "Iniciantes (Ano B - 1T)".
 * - Primeiros Passos has no year cycle: its kits are matched by quarter only and
 *   never get a year swap.
 * - A target kit that was filled by hand (has posts, none cloned) is skipped.
 * - New posts are created as drafts; editors publish them once the files are on B2.
 * - Member posts keep their featured image; the kit's own image is left to the editor,
 *   since its artwork changes every quarter.
 * - Re-running is safe: posts already cloned into the target kit are skipped.
 * - Prints every expected B2 file path so uploads can match the links exactly.
 */
class PaCliVejKits {

  const KIT_TITLES = ['Primeiros Passos', 'Iniciantes', 'Jardim de Infância', 'Primários'];
  const CLONED_FROM = '_vej_cloned_from';

  // Meta that belongs to the source post only.
  const SKIP_META = ['_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', self::CLONED_FROM];

  private $from;
  private $to;
  private $fromYear;
  private $toYear;
  private $swapYear = false; // per group: the source kit has a year and it changes
  private $dryRun;

  /**
   * Clone the VEJ kit member posts from one quarter to the next.
   *
   * ## OPTIONS
   *
   * --from=<quarter>
   * : Source year and quarter, e.g. A4T. The year may be left out (4T) while only
   * one year has kits for that quarter.
   *
   * --to=<quarter>
   * : Target year and quarter, e.g. B1T.
   *
   * [--skip=<groups>]
   * : Comma-separated groups to leave out: primeiros-passos, iniciantes,
   * jardim-de-infancia, primarios.
   *
   * [--dry-run]
   * : Show what would be created without writing anything.
   *
   * @when after_wp_load
   */
  public function clone($args, $assoc) {
    [$this->fromYear, $this->from] = $this->parsePeriod($assoc['from']);
    [$this->toYear, $this->to]     = $this->parsePeriod($assoc['to']);
    $this->dryRun = \WP_CLI\Utils\get_flag_value($assoc, 'dry-run', false);
    $skip         = $this->parseSkip($assoc['skip'] ?? '');

    if (($this->fromYear === null) !== ($this->toYear === null))
      \WP_CLI::error('Give the year in both --from and --to, or in neither.');

    if ($this->from === $this->to && $this->fromYear === $this->toYear)
      \WP_CLI::error('--from and --to must differ.');

    if ($this->dryRun)
      \WP_CLI::log('DRY RUN: nothing will be written.');

    $b2Paths = [];

    foreach (self::KIT_TITLES as $group) {
      if (in_array(sanitize_title($group), $skip, true)) {
        \WP_CLI::log(sprintf("\n== %s: skipped (--skip)", $group));
        continue;
      }

      $sourceKit = $this->findKit($group, $this->fromYear, $this->from);
      $targetKit = $this->findKit($group, $this->toYear, $this->to);

      if (!$sourceKit || !$targetKit) {
        \WP_CLI::warning(sprintf('%s: kit missing (source %s, target %s), skipping.', $group, $sourceKit ? $sourceKit->ID : '-', $targetKit ? $targetKit->ID : '-'));
        continue;
      }

      if ($sourceKit->ID === $targetKit->ID) {
        \WP_CLI::warning(sprintf('%s: source and target are the same kit (%d), skipping.', $group, $sourceKit->ID));
        continue;
      }

      $this->swapYear = $this->fromYear !== $this->toYear && $this->kitYear($sourceKit) !== null;

      $targetValue = get_field('downloads_kits', $targetKit->ID, false) ?: [];
      $targetIds   = array_filter(explode(',', $targetValue['sticky'] ?? ''));
      $existing    = $this->clonedSources($targetIds);

      if (!$existing && $this->hasLivePosts($targetIds)) {
        \WP_CLI::warning(sprintf('%s: kit %d was already filled by hand, skipping.', $group, $targetKit->ID));
        continue;
      }

      \WP_CLI::log(sprintf("\n== %s: kit %d (%s) -> kit %d (%s)", $group, $sourceKit->ID, $sourceKit->post_title, $targetKit->ID, $targetKit->post_title));

      foreach ($this->kitPostIds($sourceKit->ID) as $sourceId) {
        $source = get_post($sourceId);

        if (!$source) {
          \WP_CLI::warning("  source post $sourceId not found, skipping.");
          continue;
        }

        $title = $this->swapTitle($source->post_title);
        $links = $this->newLinks($sourceId);

        foreach ($links as $link)
          $b2Paths[] = rawurldecode(preg_replace('#^https://[^/]+/(upasd-recursos/)?#', '', $link));

        if (isset($existing[$sourceId])) {
          \WP_CLI::log(sprintf('  = %s (already cloned as %d)', $title, $existing[$sourceId]));
          continue;
        }

        if ($this->swapQuarter($source->post_title) === $source->post_title && $this->from !== $this->to)
          \WP_CLI::warning("  title of $sourceId has no {$this->from}T marker: \"$title\"");

        if ($this->swapYear && $this->swapYear($source->post_title) === $source->post_title)
          \WP_CLI::warning("  title of $sourceId has no \"Ano {$this->fromYear}\" marker: \"$title\"");

        \WP_CLI::log(sprintf('  + %s (%d files, from %d)', $title, count($links), $sourceId));

        if ($this->dryRun)
          continue;

        $targetIds[] = $this->clonePost($source, $title);
      }

      if (!$this->dryRun) {
        $targetValue['sticky'] = implode(',', array_unique($targetIds));
        update_field('downloads_kits', $targetValue, $targetKit->ID);
      }
    }

    \WP_CLI::log("\n== Files expected on B2 (bucket upasd-recursos):");
    foreach (array_unique($b2Paths) as $path)
      \WP_CLI::log('  ' . $path);

    \WP_CLI::success($this->dryRun ? 'Dry run finished.' : 'Done. New posts are drafts; publish them once the files are uploaded.');
  }

  private function clonePost($source, $title) {
    $newId = wp_insert_post([
      'post_type'    => $source->post_type,
      'post_status'  => 'draft',
      'post_title'   => $title,
      'post_name'    => sanitize_title($title),
      'post_content' => $source->post_content,
      'post_excerpt' => $source->post_excerpt,
      'post_author'  => $source->post_author,
    ], true);

    if (is_wp_error($newId))
      \WP_CLI::error($newId);

    foreach (get_object_taxonomies($source->post_type) as $taxonomy)
      wp_set_object_terms($newId, wp_get_object_terms($source->ID, $taxonomy, ['fields' => 'ids']), $taxonomy);

    // Copies featured image, Yoast primary terms and the ACF downloads repeater as-is.
    foreach (get_post_meta($source->ID) as $key => $values) {
      if (in_array($key, self::SKIP_META, true))
        continue;

      foreach ($values as $value) {
        $value = maybe_unserialize($value);

        if (preg_match('/^downloads_\d+_link$/', $key))
          $value = $this->swapLink($value);

        add_post_meta($newId, $key, wp_slash($value));
      }
    }

    add_post_meta($newId, self::CLONED_FROM, $source->ID);

    return $newId;
  }

  // Kits of groups without a year cycle ("Primeiros Passos (4T)") match any year.
  private function findKit($group, $year, $quarter) {
    $matches = [];

    foreach (get_posts(['post_type' => 'kit', 'post_status' => 'any', 'posts_per_page' => -1]) as $kit) {
      if (strpos($kit->post_title, $group) !== 0 || !preg_match('/\b' . $quarter . 'T\)$/', $kit->post_title))
        continue;

      $kitYear = $this->kitYear($kit);

      if ($year === null || $kitYear === null || $kitYear === $year)
        $matches[] = $kit;
    }

    if (count($matches) > 1)
      \WP_CLI::error(sprintf(
        '%s: several kits match %s%sT (%s). Include the year, e.g. --from=A4T --to=B1T, or rename the duplicates.',
        $group, $year ?? '', $quarter, implode(', ', array_map(function ($kit) {
          return $kit->ID . ' "' . $kit->post_title . '"';
        }, $matches))
      ));

    return $matches[0] ?? null;
  }

  // "Iniciantes (Ano A - 4T)" -> "A"; null for kits without a year.
  private function kitYear($kit) {
    return preg_match('/\(Ano ([A-C])\b/', $kit->post_title, $m) ? $m[1] : null;
  }

  private function hasLivePosts(array $ids) {
    foreach ($ids as $id) {
      $post = get_post($id);

      if ($post && $post->post_status !== 'trash')
        return true;
    }

    return false;
  }

  private function kitPostIds($kitId) {
    $value = get_field('downloads_kits', $kitId, false);

    return array_map('intval', array_filter(explode(',', $value['sticky'] ?? '')));
  }

  // source post ID => clone ID, for posts already in the target kit.
  private function clonedSources(array $ids) {
    $map = [];

    foreach ($ids as $id) {
      if ($from = get_post_meta($id, self::CLONED_FROM, true))
        $map[(int) $from] = (int) $id;
    }

    return $map;
  }

  private function newLinks($sourceId) {
    $rows = get_field('downloads', $sourceId, false) ?: [];

    return array_map(function ($row) {
      return $this->swapLink($row['field_cec51b2d'] ?? '');
    }, $rows);
  }

  private function swapTitle($text) {
    $text = $this->swapQuarter($text);

    return $this->swapYear ? $this->swapYear($text) : $text;
  }

  // "Ano A" -> "Ano B"
  private function swapYear($text) {
    return preg_replace('/(?<=\bAno )' . $this->fromYear . '(?!\p{L})/u', $this->toYear, $text);
  }

  // "3T", "3.ºT", "3ºT" -> same form with the target quarter.
  private function swapQuarter($text) {
    return preg_replace('/(?<!\d)' . $this->from . '(\.º|º)?T(?![a-z])/u', $this->to . '$1T', $text);
  }

  // Folder segments "/ano-a/" and "/3T/", plus "3T" / "3º" / "3_T" and
  // "Ano A" / "_A_3_T" in the file name.
  private function swapLink($url) {
    $url = str_replace('/' . $this->from . 'T/', '/' . $this->to . 'T/', $url);

    if ($this->swapYear)
      $url = str_replace('/ano-' . strtolower($this->fromYear) . '/', '/ano-' . strtolower($this->toYear) . '/', $url);

    $dir  = substr($url, 0, strrpos($url, '/') + 1);
    $file = substr($url, strlen($dir));
    $name = rawurldecode($file);

    // Year first: "_A_3_T" is recognised by the source quarter that follows it.
    if ($this->swapYear)
      $name = preg_replace('/(?<=Ano[ _-])' . $this->fromYear . '(?!\p{L})|(?<=[ _-])' . $this->fromYear . '(?=[ _-]?' . $this->from . '(?:T|º|_T))/u', $this->toYear, $name);

    $name = preg_replace('/(?<!\d)' . $this->from . '(T|º|_T)/u', $this->to . '$1', $name);

    // Re-encode only when the name changed, so untouched links stay byte-identical.
    if ($name !== rawurldecode($file))
      $file = rawurlencode($name);

    return $dir . $file;
  }

  // "A4T" -> ["A", "4"], "4T" -> [null, "4"]
  private function parsePeriod($period) {
    if (!preg_match('/^([A-C])?[ -]?([1-4])T$/i', trim($period), $m))
      \WP_CLI::error("Invalid period \"$period\", expected a year A-C and a quarter 1T-4T, e.g. B1T.");

    return [$m[1] === '' ? null : strtoupper($m[1]), $m[2]];
  }

  private function parseSkip($value) {
    $skip    = array_filter(array_map('trim', explode(',', $value)));
    $unknown = array_diff($skip, array_map('sanitize_title', self::KIT_TITLES));

    if ($unknown)
      \WP_CLI::error('Unknown group in --skip: ' . implode(', ', $unknown));

    return $skip;
  }

}

\WP_CLI::add_command('vej-kits', 'PaCliVejKits');
