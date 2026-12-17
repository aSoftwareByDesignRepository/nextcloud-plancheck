<?php
/** @var array $_ @var \OCP\IL10N $l */

// app.css carries the nav-footer (Help popover) styles — page-start
// renders the footer on every shell page, so omitting it leaves Help
// unstyled and dead (20261215 contract).
\OCP\Util::addStyle('plancheck', 'app');
\OCP\Util::addScript('plancheck', 'common/app-feedback');

include __DIR__ . '/common/page-start.php';
include __DIR__ . '/' . $_['pageTemplate'] . '.php';
include __DIR__ . '/common/page-end.php';
