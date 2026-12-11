<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Settings;
use OCP\AppFramework\Http\TemplateResponse; use OCP\IConfig; use OCP\Settings\ISettings; use OCP\IUserSession;
class PersonalSettings implements ISettings {
 public function __construct(private readonly IConfig $config, private readonly IUserSession $session) {}
 public function getForm(): TemplateResponse { $uid=$this->session->getUser()?->getUID()??''; return new TemplateResponse('plancheck','settings/personal',['notifOptout'=>$uid!==''&&(string)$this->config->getUserValue($uid,'plancheck','notif_optout','0')==='1','welcomeSeeded'=>$uid!==''&&(string)$this->config->getUserValue($uid,'plancheck','welcome_seeded','0')==='1']); }
 public function getSection(): string { return 'plancheck'; }
 public function getPriority(): int { return 50; }
}
