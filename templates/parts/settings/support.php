<?php /** @var array $_ @var \OCP\IL10N $l */
$supportUsLinks = $_['supportUsLinks'] ?? null;
$supportUsCssPrefix = 'plc';
$supportUsShellPrefix = 'plc';
$supportUsBtnPrimaryClass = 'plc-btn plc-btn--primary';
$supportUsBtnSecondaryClass = 'plc-btn plc-btn--secondary';
$supportUsPresentation = 'page';
if (isset($supportUsLinks) && $supportUsLinks) {
	include __DIR__ . '/../support-us-section.php';
}
?>
