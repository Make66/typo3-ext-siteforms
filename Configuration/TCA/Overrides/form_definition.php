<?php

defined('TYPO3') or die();

// Allow form definitions on site root pages (core: root level only), whatever the page's doktype.
$GLOBALS['TCA']['form_definition']['ctrl']['rootLevel'] = -1;
$GLOBALS['TCA']['form_definition']['ctrl']['security']['ignorePageTypeRestriction'] = true;
