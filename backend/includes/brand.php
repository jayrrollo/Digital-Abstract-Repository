<?php
/**
 * includes/brand.php
 * Shared CCT-RDE header brand (logos + subtitle + title) used in the top bar
 * of the student dashboard, Find an Adviser, and the search page, so all
 * three look the same. Styles: css/brand.css
 */
if (!function_exists('cct_rde_brand')) {
  function cct_rde_brand(string $base_url, string $href, string $prefixHtml = '', string $aria = ''): string {
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $aria = $aria !== '' ? $aria : 'CCT-RDE Research Abstract Repository';
    return '<a class="navbar-brand cct-brand" href="' . $h($href) . '" aria-label="' . $h($aria) . '">'
      . $prefixHtml
      . '<span class="cct-brand__logos">'
      .   '<img src="' . $h($base_url) . 'img/Logos/CCT_LOGO.png" alt="City College of Tagaytay logo" class="cct-brand__logo cct-brand__logo--cct" width="52" height="52" decoding="async">'
      .   '<img src="' . $h($base_url) . 'img/Logos/RDE_LOGO.png" alt="Research, Development and Extension Services logo" class="cct-brand__logo cct-brand__logo--rde" width="52" height="52" decoding="async">'
      . '</span>'
      . '<span class="cct-brand__text">'
      .   '<span class="cct-brand__kicker">City College of Tagaytay &middot; Research, Development and Extension Services</span>'
      .   '<span class="cct-brand__title">CCT-RDE Research Abstract Repository</span>'
      . '</span>'
      . '</a>';
  }
}
