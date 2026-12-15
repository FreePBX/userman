<?php
// vim: set ai ts=4 sw=4 ft=php:
/**
 * 
 * License for all code of this FreePBX module can be found in the license file inside the module directory
 * @copyright 2013 Schmooze Com Inc.
 * @copyright 2018 Sangoma Technologies
 * 
 */
 namespace FreePBX\modules;
use FreePBX\modules\Userman\Auth\GlobalAuth;
use FreePBX\modules\Userman\Auth\Base;
use FreePBX\modules\Userman\Auth\Auth;
use moduleHook;
use modgettext;
use FreePBX;
use CI_Email;
use FreePBX\modules\Userman\PasswordExpReminder;
include __DIR__."/vendor/autoload.php";
use BMO;
use FreePBX_Helpers;
use PDO;
use Exception;
use Ramsey\Uuid\Uuid;
use ZxcvbnPhp\Zxcvbn as Zxcvbn;

class Userman extends FreePBX_Helpers implements BMO {
	private array $registeredFunctions = [];
	private $message = '';
	private string $userTable = 'userman_users';
	private string $userSettingsTable = 'userman_users_settings';
	private string $groupTable = 'userman_groups';
	private string $groupSettingsTable = 'userman_groups_settings';
	private string $directoryTable = 'userman_directories';
	private $brand = 'FreePBX';
	private string $tokenExpiration = "1 day";
	private array $directories = [];
	private ?GlobalAuth $globalDirectory = null;

	private array $moduleGroupSettingsCache = [];
	private array $moduleUserSettingsCache = [];

	private array $allUsersCache = [];
	private array $allGroupsByUserCache = [];

	private static $displayNameSyncInProgress = false;

	private string $displayNameTemplateCreator = 'Template Creator';
	private string $userNameTemplateCreator = 'FreePBXUCPTemplateCreator';

	private const REMOTE_AUTH_MAX_ATTEMPTS = 5;
	private const REMOTE_AUTH_WINDOW = 60;
	private const REMOTE_AUTH_LOCKOUT = 900;
	private const REMOTE_AUTH_BACKOFF_BASE_MS = 250;
	private const REMOTE_AUTH_BACKOFF_MAX_MS = 4000;
	private const REMOTE_AUTH_CSRF_PURPOSE = 'userman-remote-auth';

	public function getUserNameTemplateCreator() {
		return $this->userNameTemplateCreator;
	}

	public function __construct($freepbx = null) {
		$this->FreePBX = $freepbx;
		$this->db = $freepbx->Database;
		$this->brand = $this->FreePBX->Config->get("DASHBOARD_FREEPBX_BRAND");

		if(!interface_exists(Base::class)) {
			include(__DIR__."/functions.inc/auth/Base.php");
		}
		if(!class_exists(Auth::class)) {
			include(__DIR__."/functions.inc/auth/Auth.php");
		}

		try {
			$this->loadActiveDirectories();
		} catch(Exception) {}
	}

	

	/**
	 * Search for users
	 * @param  string $query   The query string
	 * @param  array $results Array of results (note that this is pass-by-ref)
	 */
	public function search($query, &$results) {
		if(!ctype_digit($query)) {
			$sql = "SELECT * FROM ".$this->userTable." WHERE (username LIKE :query or description LIKE :query or fname LIKE :query or lname LIKE :query or displayname LIKE :query or title LIKE :query or company LIKE :query or department LIKE :query or email LIKE :query)";
			$sth = $this->db->prepare($sql);
			$sth->execute(["query" => "%".$query."%"]);
			$rows = $sth->fetchAll(PDO::FETCH_ASSOC);
			foreach($rows as $entry) {
				$entry['displayname'] = !empty($entry['displayname']) ? $entry['displayname'] : trim($entry['fname'] . " " . $entry['lname']);
				$entry['displayname'] = !empty($entry['displayname']) ? $entry['displayname'] : $entry['username'];
				$results[] = ["text" => $entry['displayname'], "type" => "get", "dest" => "?display=userman&action=showuser&user=".$entry['id']];
			}
		}
	}

	public function getRightNav($request) {
		if(isset($request['action'])) {
			$permissions = $this->getAuthAllPermissions($request['directory']);
			return load_view(__DIR__."/views/rnav.php",["action" => $request['action'], "directory" => $request['directory'], "permissions" => $permissions]);
		} else {
			return '';
		}
	}

	/**
	 * Old create object
	 * Dont use this unless you know what you are doing
	 * Accessibility of Userman should be done through BMO
	 * @return object Userman Object
	 */
	public function create() {
		static $obj;
		if (!isset($obj) || !is_object($obj)) {
			$obj = new \FreePBX\modules\Userman();
		}
		return $obj;
	}

	public function install() {
		$auth = $this->getConfig('auth');

		$check = ["authFREEPBXSettings" => "freepbx", "authMSADSettings" => 'msad', "authOpenLDAPSettings" => 'openldap', "authVoicemailSettings" => 'voicemail'];

		$inuse = [];
		$sql = "SELECT DISTINCT auth FROM userman_users WHERE auth REGEXP '^[A-Za-z]+$'";
		$sth = $this->FreePBX->Database->prepare($sql);
		$sth->execute();
		$res = $sth->fetchAll(PDO::FETCH_ASSOC);
		foreach($res as $dat) {
			$inuse[] = strtolower((string) $dat['auth']);
		}

		foreach($check as $key => $driver) {
			$settings = $this->getConfig($key);
			if((strtolower((string) $auth) == $driver) || in_array($driver,$inuse) || !empty($settings)) {
				$active = false;
				if((empty($auth) && ($driver == 'freepbx')) || (!empty($auth) && strtolower((string) $auth) == $driver)) {
					$active = true;
				}
				$id = $this->addDirectory(ucfirst($driver), sprintf(_('Imported %s directory'),$driver), $active, $settings);
				if(!empty($id)) {
					$sql = "UPDATE userman_users SET auth = ? WHERE LOWER(auth) = '".$driver."'";
					$sth = $this->FreePBX->Database->prepare($sql);
					$sth->execute([$id]);
					$sql = "UPDATE userman_groups SET auth = ? WHERE LOWER(auth) = '".$driver."'";
					$sth = $this->FreePBX->Database->prepare($sql);
					$sth->execute([$id]);
					if(strtolower((string) $auth) == $driver) {
						$this->setDefaultDirectory($id);
					}
				}
				$this->setConfig($key,false);
			}
		}
		if(!empty($auth)) {
			$this->setConfig('auth',false);
		}

		$directories = $this->getAllDirectories();
		if(empty($directories)) {
			$id = $this->addDirectory('Freepbx', _("PBX Internal Directory"), true, []);
			$this->setDefaultDirectory($id);
		}

		$dir = $this->getDefaultDirectory();
		if($dir['driver'] == 'Freepbx') {
			$this->addDefaultGroupToDirectory($dir['id']);
		}
	}

	/**
	 * Get the ID of the automatically created group
	 * @return int The group ID
	 */
	public function getAutoGroup() {
		return $this->getConfig("autoGroup");
	}
	public function uninstall() {
		$settings_to_remove = array('AMPUSERMANEMAILFROM, USERMAN_ENABLE_CALL_ACTIVITY_GROUPS', 'USERMAN_CALL_ACTIVITY_GRP_USER_LIMIT', 'USERMAN_REMOTE_IP_SOURCE');
		$this->FreePBX->Config->remove_conf_settings($settings_to_remove);
	}
	public function backup(){

	}
	public function restore($backup){

	}
	public function genConfig() {

	}

	public function writeConfig($conf){
	}

	/**
	 * password_policies
	 *
	 * @param  array $rules
	 * @param  sting $password
	 * @return array 
	 *         status = bool
	 *         error  = array
	 */
	function password_policies($password = "", $threshold = false){
		$zxcvbn 		= new Zxcvbn();
		if($threshold == false){
			$weak 			= $zxcvbn->passwordStrength($password, []);
			$threshold		= $weak["score"];	
		}

		$error 			= $t = [];
		$error_message 	= _("Password should contain minimum %d %s character(s), detected = %d");
		$pwdSettings 	= $this->getConfig('pwdSettings');
		if(empty($pwdSettings)){
			$this->setDefaultPwdSettings();
			$pwdSettings	= $this->getConfig("pwdSettings");
		}
		$pwdSettings		= json_decode((string) $pwdSettings, true, 512, JSON_THROW_ON_ERROR);
		extract($pwdSettings);
		$rules 			= ["Length"        => ["enabled" => $pwd_length_enable, "min" => $pwd_length_value], "Uppercase"     => ["enabled" => $pwd_uppercase_enable, "min" => $pwd_uppercase_value], "Lowercase"     => ["enabled" => $pwd_lowercase_enable, "min" => $pwd_lowercase_value], "Numeric"       => ["enabled" => $pwd_numeric_enable, "min" => $pwd_numeric_value], "Special"       => ["enabled" => $pwd_special_enable, "min" => $pwd_special_value], "Punctuation"   => ["enabled" => $pwd_punctuation_enable, "min" => $pwd_punctuation_value], "Threshold"		=> ["enabled" => $pwd_threshold_enable, "min" => $pwd_threshold_value], "Note"          => ["enabled" => true]];
						
		foreach($rules as $rule => $values){
			/**
			 * rule => enabled, min
			 */
			
			switch($rule){
				case "Length":
					/* Lenght of password */
					if($values["enabled"] == "yes" && (strlen($password) < $values["min"])){
						$error["length"] = sprintf(_("Password should have minimum %d characters, detected = %d"), $values["min"], strlen($password));
					}
					break;
				case "Uppercase":
					/* Uppercase  */                
					if($values["enabled"] == "yes"){
						$t["Uppercase"]	= "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
						$template   = str_split($t["Uppercase"]);
						$occurU     = 0;
						foreach($template as $char){
							$occurU += substr_count($password, $char);
						}
						if($occurU < $values["min"] && $values["min"] > 0 ){
							$error["Uppercase"] = sprintf($error_message, $values["min"], "<b>$rule</b>", $occurU );
							break;
						}
					}
					break;
				case "Lowercase":
					/* Lowercase */
					if($values["enabled"] == "yes"){
						$t["Lowercase"] = "abcdefghijklmnopqrstuvwxyz";
						$template   = str_split($t["Lowercase"]);
						$occurL     = 0;
						foreach($template as $char){
							$occurL += substr_count($password, $char);
						}
						if($occurL < $values["min"] && 0 < $values["min"] ){
							$error["Lowercase"] = sprintf($error_message, $values["min"], "<b>$rule</b>", $occurL);
							break;
						}
					}
					break;
				case "Numeric":
					/* Numeric */
					if($values["enabled"] == "yes"){
						$t["Numeric"] = "0123456789";
						$template   =  str_split($t["Numeric"]);
						$occurN     = 0;
						foreach($template as $char){
							$occurN += substr_count($password, strval($char));
						} 
						if($occurN < $values["min"] && 0 < $values["min"] ){
							$error["Numeric"] = sprintf($error_message, $values["min"], "<b>$rule</b>", $occurN);
							break;
						}
					}
					break;
				case "Special":
					/* Special characters */
					if($values["enabled"] == "yes"){
						$t["Special"] = "\\/%*\$&(+-_@){}[]";
						$template   =  str_split($t["Special"]);
						$occurS     = 0;
						foreach($template as $char){
							$occurS += substr_count($password, $char);
						}
						if($occurS < $values["min"] && $values["min"] > 0 ){
							$error["Special"] = sprintf($error_message, $values["min"], "<b>$rule</b>", $occurS );
							break;
						}
					}
					break;
				case "Punctuation":
					/* Punctuation characters */
					if($values["enabled"] == "yes"){
						$t["Punctuation"]	= ".,;: !?'";
						$template 	= str_split($t["Punctuation"]);
						$occurP     = 0;
						foreach($template as $char){
							$occurP += substr_count($password, $char);
						}
						if($occurP < $values["min"] && $values["min"] > 0 ){
							$error["Punctuation"] = sprintf($error_message, $values["min"], "<b>$rule</b>", $occurP );
							break;
						}
					}
					break;	
				case "Threshold":
					if($values["enabled"] == "yes"){
						if($threshold < $values["min"] && $values["min"] > 0 ){
							$content = "<br><i>"._("(0 - being Really Weak, 4 - being Strong)")."</i>";
							$error["Threshold"] = sprintf(_("Password should have minimum %s value of %d, detected = %d").$content, "<b>$rule</b>", $values["min"], $threshold );
							break;
						}
					}
					break;
				case "Note":
					if ($values["enabled"] == "yes") {
						if(!empty($error)){
							$error["Note"] = sprintf(_("These requirements can be adjusted in the Authentication Settings tab, found in User Manager's Settings."));
						}
					}
					break;
				default:
					$error["default"] = sprintf(_("Cannot manage this rule: %s."), $rule);
			}
		}
		$status = false;;

		if(empty($error)){
			$status = true;
		}

		return ["status" => $status, "error" => $error, "templates" => $t];
	}

	/**
	 * Quick create display
	 * @return array The array of the display
	 */
	public function getQuickCreateDisplay() {
		$userarray = [];
  $directory = $this->getDefaultDirectory();
		$groups = $this->getAllGroups($directory['id']);
		$permissions = $this->getAuthAllPermissions($directory['id']);
		$dgroups = $this->getDefaultGroups($directory['id']);
		$dgroups = !empty($dgroups) ? $dgroups : [];
		$usersC = [];  // Initialize the array.
		foreach($this->FreePBX->Core->getAllUsers() as $user) {
			$usersC[] = $user['extension'];
		}
		$userarray['none'] = _("None");
		foreach($this->getAllUsers() as $user) {
			if($user['default_extension'] != 'none' && in_array($user['default_extension'],$usersC)) {
				//continue;
			}
			$userarray[$user['id']] = $user['username'];
		}
		return [1 => [['html' => load_view(__DIR__.'/views/quickCreate.php',["users" => $userarray, "dgroups" => $dgroups, "groups" => $groups, "permissions" => $permissions])]]];
	}

	/**
	 * Quick Create hook
	 * @param string $tech      The device tech
	 * @param int $extension The extension number
	 * @param array $data      The associated data
	 */
	public function processQuickCreate($tech, $extension, $data) {
		if(isset($data['um']) && $data['um'] == "yes") {
			if (isset($data['password']) && !empty($data['password'])) {
				$pass = $data['password'];
			} else {
				$pass = md5(uniqid());
			}
			$directory = $this->getDefaultDirectory();
			$ret = $this->addUserByDirectory($directory['id'], $extension, $pass, $extension, _('Autogenerated user on new device creation'), ['email' => $data['email'], 'displayname' => $data['name']]);
			if($ret['status']) {
				$this->setGlobalSettingByID($ret['id'],'assigned',[$extension]);
				$autoEmail = $this->getGlobalsetting('autoEmail');
				$autoEmail = is_null($autoEmail) ? true : $autoEmail;
				if($autoEmail) {
					$this->sendWelcomeEmail($ret['id'], $pass);
				}
				$permissions = $this->getAuthAllPermissions($directory['id']);
				if($permissions['modifyGroup']) {
					if(!empty($data['um-groups'])) {
						$groups = $this->getAllGroups();
						foreach($groups as $group) {
							if(in_array($group['id'],$data['um-groups']) && !in_array($ret['id'],$group['users'])) {
								$group['users'][] = $ret['id'];
								$this->updateGroup($group['id'],$group['groupname'], $group['groupname'], $group['description'], $group['users']);
							}
						}
					}
				}
				$tempid = $this->getCombinedModuleSettingByID($ret['id'],'ucp|template','templateid');
				if(!empty($tempid)) {
					$this->updateUserUcpByTemplate($ret['id'],$tempid);
				}
			}
		} elseif(isset($data['um-link'])) {
			$ret = $this->getUserByID($data['um-link']);
			if(!empty($ret)) {
				$this->updateUser($ret['id'], $ret['username'], $ret['username'], $extension, $ret['description']);
				$this->setGlobalSettingByID($ret['id'],'assigned',[$extension]);
				$autoEmail = $this->getGlobalsetting('autoEmail');
				$autoEmail = is_null($autoEmail) ? true : $autoEmail;
				if($autoEmail) {
					$this->sendWelcomeEmail($ret['id']);
				}
			}
		}
	}

	/**
	 * Set display message in user manager
	 * Used when upating or adding a user
	 * @param [type] $message [description]
	 * @param string $type    [description]
	 */
	public function setMessage($message,$type='info') {
		$this->message = ['message' => $message, 'type' => $type];
		return true;
	}

	/**
	 * Config Page Init
	 * @param string $display The display name of the page
	 */
	public function doConfigPageInit($display) {
		$request = freepbxGetSanitizedRequest();
		if(isset($request['action']) && $request['action'] == 'deluser') {
			$ret = $this->deleteUserByID($request['user']);
			$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
			return true;
		}
		if(isset($request['action']) && $request['action'] == 'delgroup') {
			$ret = $this->deleteGroupByGID($request['user']);
			$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
			return true;
		}
		if(isset($request['action']) && $request['action'] == 'delucptemplate') {
			$ret = $this->deleteUcpTemplateByID($request['template']);
			$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
			return true;
		}
		if(isset($request['submittype'])) {
			switch($request['type']) {
				case 'directory':
					$auths = [];
					$config = false;
					foreach($this->getDirectoryDrivers() as $auth) {
						if($auth == $request['authtype']) {
							$class = 'FreePBX\modules\Userman\Auth\\'.$auth;
							$config = $class::saveConfig($this, $this->FreePBX);
							break;
						}
					}
					if($config === false) {
						$this->message = ['message' => _("There was an error saving the configuration"), 'type' => 'danger'];
						return false;
					}
					$config['sync'] = !empty($request['sync']) ? $request['sync'] : '';
					if(!empty($request['id'])) {
						if ( empty ( $config['password'] ) ) {
							$auth_settings = $this->getConfig("auth-settings", $request['id']);
							$config['password'] = $auth_settings['password'] ?? '';
						}
						$id = $this->updateDirectory($request['id'], $request['name'], $request['enable'], $config);
					} else {
						$id = $this->addDirectory($request['authtype'], $request['name'], $request['enable'], $config);
					}
					if(method_exists($this->directories[$id] ?? '','sync')) {
						$this->directories[$id]->sync();
						$this->syncDisplayNamesAfterDirectorySync($id);
					}
				break;
				case 'group':
					$groupname = !empty($request['name']) ? $request['name'] : '';
					$description = !empty($request['description']) ? $request['description'] : '';
					$prevGroupname = !empty($request['prevGroupname']) ? $request['prevGroupname'] : '';
					$directory = $request['directory'];
					$users = !empty($request['users']) ? (gettype($request['users']) == 'string' ? explode(',',$request['users']) : $request['users']) : [];
					$extraData = ['language' => $request['language'] ?? null, 'timezone' => $request['timezone'] ?? null, 'timeformat' => $request['timeformat'] ?? null, 'dateformat' => $request['dateformat'] ?? null, 'datetimeformat' => $request['datetimeformat'] ?? null];
					if($request['group'] == "") {
						$ret = $this->addGroupByDirectory($directory, $groupname, $description, $users);
						if($ret['status']) {
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						} else {
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
							return false;
						}
					} else {
						$ret = $this->updateGroup($request['group'],$prevGroupname, $groupname, $description, $users, false, $extraData);
						if($ret['status']) {
							if ($this->FreePBX->Modules->checkStatus('endpoint')
								&& method_exists($this->FreePBX->Endpoint(), 'getTemplateSettingsByIds'))
							{
								$res = $this->FreePBX->Endpoint->getTemplateSettingsByIds(['use_native_apps']);
								if (in_array(['use_native_apps' => 1], $res)) {
									$ret['message'] = $ret['message'] . "<br><br>" .
										_("We recommend that any users in this group using Sangoma's S, D & P series phones configured through Endpoint Manager, please rebuild their phone configuration, and apply any changes made to the Phone Apps Settings.");
								}
							}

							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						} else {
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
							return false;
						}
					}

					$pbx_login = ($request['pbx_login'] == "true") ? true : false;
					$this->setGlobalSettingByGID($ret['id'],'pbx_login',$pbx_login);

					$pbx_admin = ($request['pbx_admin'] == "true") ? true : false;
					$this->setGlobalSettingByGID($ret['id'],'pbx_admin',$pbx_admin);

					$this->setGlobalSettingByGID($ret['id'],'pbx_low',$request['pbx_low']);
					$this->setGlobalSettingByGID($ret['id'],'pbx_high',$request['pbx_high']);
					$this->setGlobalSettingByGID($ret['id'],'pbx_landing', $request['pbx_landing']);
					$this->setGlobalSettingByGID($ret['id'],'pbx_modules',(!empty($request['pbx_modules']) ? $request['pbx_modules'] : []));
				break;
				case 'user':

					$directory = $request['directory'];
					$username = !empty($request['username']) ? $request['username'] : '';
					$password = !empty($request['password']) ? htmlspecialchars_decode($request['password']) : '';
					$description = !empty($request['description']) ? $request['description'] : '';
					$prevUsername = !empty($request['prevUsername']) ? $request['prevUsername'] : '';
					$prevEmail = !empty($request['prevEmail']) ? $request['prevEmail'] : '';
					$assigned = !empty($request['assigned']) ? $request['assigned'] : [];
					$extraData = ['fname' => $request['fname'] ?? null, 'lname' => $request['lname'] ?? null, 'title' => $request['title'] ?? null, 'company' => $request['company'] ?? null, 'department' => $request['department'] ?? null, 'language' => $request['language'] ?? null, 'timezone' => $request['timezone'] ?? null, 'timeformat' => $request['timeformat'] ?? null, 'dateformat' => $request['dateformat'] ?? null, 'datetimeformat' => $request['datetimeformat'] ?? null, 'email' => $request['email'] ?? null, 'cell' => $request['cell'] ?? null, 'work' => $request['work'] ?? null, 'home' => $request['home'] ?? null, 'fax' => $request['fax'] ?? null, 'displayname' => $request['displayname'] ?? null, 'prevEmail' => $prevEmail];
					$default = !empty($request['defaultextension']) ? $request['defaultextension'] : 'none';
					if($request['user'] == "") {
						$add = true;
						$ret = $this->addUserByDirectory($directory, $username, $password, $default, $description, $extraData);
						if($ret['status']) {
							$this->setGlobalSettingByID($ret['id'],'assigned',$assigned);
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						} else {
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						}
					} else { 
						$add = false;
						$password = ($password != '******') ? $password : null;
						$ret = $this->updateUser($request['user'], $prevUsername, $username, $default, $description, $extraData, $password);
						if($ret['status']) {
							if ($this->FreePBX->Modules->checkStatus('endpoint')
								&& method_exists($this->FreePBX->Endpoint(), 'getTemplateSettingsByIds'))
							{
								$res = $this->FreePBX->Endpoint->getTemplateSettingsByIds(['use_native_apps']);
								if (in_array(['use_native_apps' => 1], $res)) {
									$ret['message'] = $ret['message'] . "<br><br>" .
										_("If the user settings have changed, please rebuild the phone configuration if the user uses Sangoma's S, D & P series phones configured through Endpoint Manager.");
								}
							}
							if (!is_null($password) && $this->FreePBX->Modules->checkStatus('sysadmin')) {
								$passwordExpiryData['id'] = $ret['id'];
								$passwordExpiryData['username'] = $username;
								$passwordExpiryData['email'] = $extraData['email'] ?? "";
								$this->pwdExpReminder()->resetPasswordExpiry($passwordExpiryData, 'ucp');
							}

							$this->setGlobalSettingByID($ret['id'],'assigned',$assigned);
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						} else {
							$this->message = ['message' => $ret['message'], 'type' => $ret['type']];
						}
					}
					if(!empty($ret['status'])) {
						if($request['pbx_login'] != "inherit") {
							$pbx_login = ($request['pbx_login'] == "true") ? true : false;
							$this->setGlobalSettingByID($ret['id'],'pbx_login',$pbx_login);
						} else {
							$this->setGlobalSettingByID($ret['id'],'pbx_login',null);
						}

						if($request['pbx_admin'] != "inherit") {
							$pbx_admin = ($request['pbx_admin'] == "true") ? true : false;
							$this->setGlobalSettingByID($ret['id'],'pbx_admin',$pbx_admin);
						} else {
							$this->setGlobalSettingByID($ret['id'],'pbx_admin',null);
						}

						$this->setGlobalSettingByID($ret['id'],'pbx_low',$request['pbx_low']);
						$this->setGlobalSettingByID($ret['id'],'pbx_high',$request['pbx_high']);
						$this->setGlobalSettingByID($ret['id'],'pbx_landing',$request['pbx_landing']);
						$this->setGlobalSettingByID($ret['id'],'pbx_modules',!empty($request['pbx_modules']) ? $request['pbx_modules'] : null);
						if(!empty($request['groups'])) {
							$groups = $this->getAllGroups();
							foreach($groups as $group) {
								if(in_array($group['id'],$request['groups']) && !in_array($ret['id'],$group['users'])) {
									$group['users'][] = $ret['id'];
									$this->updateGroup($group['id'],$group['groupname'], $group['groupname'], $group['description'], $group['users'], true);
								} elseif(!in_array($group['id'],$request['groups']) && in_array($ret['id'],$group['users'])) {
									$group['users'] = array_diff($group['users'], [$ret['id']]);
									$this->updateGroup($group['id'],$group['groupname'], $group['groupname'], $group['description'], $group['users'], true);
								}
							}
						} else {
							$groups = $this->getGroupsByID($ret['id']);
							foreach($groups as $gid) {
								$group = $this->getGroupByGID($gid);
								$group['users'] = array_diff($group['users'], [$ret['id']]);
								$this->updateGroup($group['id'],$group['groupname'], $group['groupname'], $group['description'], $group['users'], true);
							}
						}
						if(isset($request['submittype']) && $request['submittype'] == "guisend") {
							if(isset($request['user']) && $request['user'] != "") {
								$data = $this->getUserByID($request['user']);
							}
							else{
								$data = $this->getUserByID($ret['id']);
							}
							$this->sendWelcomeEmail($data['id'], $password);
						}
						$prevtempid = $this->getConfig('template_id', $ret['id']);
						//only on Add case we need to generate the widgets
						if($add){
							if($request['assign_template'] ?? '' === 'true') {
								$tempid = $request['templateid'] ?? '';
								if(!empty($tempid) && $prevtempid != $tempid) {
									$this->updateUserUcpByTemplate($ret['id'],$tempid);
								}
							} elseif($request['assign_template'] ?? '' === 'inherit') {
								$tempid = $this->getCombinedModuleSettingByID($ret['id'],'ucp|template','templateid');
								if(!empty($tempid) && $prevtempid != $tempid) {
									$this->updateUserUcpByTemplate($ret['id'],$tempid);
								}
							}
							if(!empty($tempid)) {
							$this->setConfig('template_id', $tempid, $ret['id']);
							}
						}

					}
				break;
				case 'general':
					$this->setGlobalsetting('emailbody',$request['emailbody']);
					$this->setGlobalsetting('emailsubject',$request['emailsubject']);
					$this->setGlobalsetting('hostname', $request['hostname']);
					$this->setGlobalsetting('autoEmail',($request['auto-email'] == "yes") ? 1 : 0);
					$this->setGlobalsetting('mailtype',$request['mailtype']);
					$pwdSettings = ['pwd_length_enable' 	=> $request['pwd_length_enable'], 'pwd_length_value' 		=> $request['pwd_length_value'], 'pwd_uppercase_enable'	=> $request['pwd_uppercase_enable'], 'pwd_uppercase_value'	=> $request['pwd_uppercase_value'], 'pwd_lowercase_enable' 	=> $request['pwd_lowercase_enable'], 'pwd_lowercase_value'	=> $request['pwd_lowercase_value'], 'pwd_numeric_enable' 	=> $request['pwd_numeric_enable'], 'pwd_numeric_value' 	=> $request['pwd_numeric_value'], 'pwd_special_enable'	=> $request['pwd_special_enable'], 'pwd_special_value' 	=> $request['pwd_special_value'], 'pwd_punctuation_enable'=> $request['pwd_punctuation_enable'], 'pwd_punctuation_value' => $request['pwd_punctuation_value'], 'pwd_threshold_enable'	=> $request['pwd_threshold_enable'], 'pwd_threshold_value' 	=> $request['pwd_threshold_value']];
					$this->setConfig("pwdSettings", json_encode($pwdSettings, JSON_THROW_ON_ERROR));
					$this->pwdExpReminder()->setPaswordConfig($request);
					$this->message = ['message' => _('Saved'), 'type' => 'success'];
					if(isset($request['sendemailtoall'])) {
						$this->sendWelcomeEmailToAll();
					}
				break;
				case 'ucptemplate':
					$uid = $request['userid'];
					$userdata = $this->getUserByID($uid);
					$templateData = ['templatename' => $request['templatename'] ?? null, 'description' => $request['description'] ?? null, 'importedfromuid' => $request['userid'] ?? null, 'importedfromuname' => $userdata['username'] ?? null, 'defaultexten' => $userdata['default_extension'] ?? null];
					if(!empty($request['id'])) {
						$templateData['id'] = $request['id'];
						$this->updateUcpTemplate($templateData);
						$this->addTemplateSettings($request['id'],$uid);
					} else {
						$id = $this->addUcpTemplate($templateData);
						$this->addTemplateSettings($id,$uid,$userdata['username']??"" ,$request['createtemp']);
					}
				break;
				case 'callactivitygroup':
					$groupid = $request['id']?? null;
					$callActivityGroupDetails = [
						'groupname' =>  $request['callactivitygroupname']?? null,
						'description' => $request['description']?? null,
						'users' => $request['users']?? null
					];
					if($groupid){
						$callActivityGroupDetails['id'] = $groupid;
						$this->updateCallActivityGroup($callActivityGroupDetails);
					} else {
						$this->addCallActivityGroup($callActivityGroupDetails);
					}
				break;
				case 'rebuilducp':
					switch($request['actiontype']){
						case 'rebuild' :
							$users = (isset($request['users_selected']) && is_array($request['users_selected'])) ? $request['users_selected'] : [];
							$userids = array_unique($users);
							$templateid = $request['templateid'];
							$this->rebuildtemplate($userids,$templateid);
						break;
						case 'merge':
							$users = (isset($request['users_selected']) && is_array($request['users_selected'])) ? $request['users_selected'] : [];
							$userids = array_unique($users);
							$templateid = $request['templateid'];
							$this->mergeTemplateWithExistingUserSettings($userids,$templateid);
						break;
					}
				break;
			}
		}
	}

	/**
	 * Get All Permissions that the Auth Type allows
	 */
	public function getAuthAllPermissions($id='') {
		if(empty($id)) {
			$directory = $this->getDefaultDirectory();
			$id = $directory['id'];
		}
		return $this->directories[$id]->getPermissions();
	}

	/**
	 * Get a Single Permisison that the Auth Type allows
	 * @param [type] $permission [description]
	 */
	public function getAuthPermission($id, $permission=null) {
		if(is_null($permission)) {
			$permission = $id;
			$directory = $this->getDefaultDirectory();
			$id = $directory['id'];
		}
		$settings = $this->directories[$id]->getPermissions();
		return $settings[$permission] ?? null;
	}

	/**
	 * Get the Action Bar (13)
	 * @param string $request The action bar
	 */
	public function getActionBar($request){
		$buttons = [];
		$request['action'] = !empty($request['action']) ? $request['action'] : '';
		$request['display'] = !empty($request['display']) ? $request['display'] : '';
		switch($request['display']) {
			case 'userman':
				$buttons = ['merge'=> ['name' => 'merge', 'id' => 'merge', 'value' => _("Merge With Existing Widgets"), 'class' => ['d-none']], 'rebuild'=> ['name' => 'rebuild', 'id' => 'rebuild', 'type'=>'button', 'value' => _("Rebuild Widgets"), 'class' => ['d-none']], 'submitsend' => ['name' => 'submitsend', 'id' => 'submitsend', 'value' => _("Submit & Send Email to User"), 'class' => ['d-none']], 'submit' => ['name' => 'submit', 'id' => 'submit', 'value' => _("Submit"), 'class' => ['d-none']], 'delete' => ['name' => 'delete', 'id' => 'delete', 'value' => _("Delete"), 'class' => ['d-none']], 'reset' => ['name' => 'reset', 'id' => 'reset', 'value' => _("Reset"), 'class' => ['d-none']], 'cancel' => ['name' => 'cancel', 'id' => 'cancel', 'value' => _("Cancel"), 'class' => ['d-none']]];

				if($request['action'] != 'showuser' && $request['action'] != 'showgroup'){
					unset($buttons['delete']);
				}

				if($request['action'] == 'showuser' || $request['action'] == 'showgroup') {
					if(!empty($request['user'])) {
						$user = $this->getUserByID($request['user']);
						$directory = $this->getDirectoryByID($user['auth']);
						$permissions = $this->getAuthAllPermissions($user['auth']);
						if($directory['locked']) {
							$buttons = [];
						}
						if(!$permissions['removeUser']) {
							unset($buttons['delete']);
						}
					} elseif(!empty($request['group'])) {
						$group = $this->getGroupByGID($request['group']);
						$directory = $this->getDirectoryByID($group['auth']);
						$permissions = $this->getAuthAllPermissions($group['auth']);
						if(!empty($group['local']) && !empty($directory['config']['localgroups'])) {
							$permissions['addGroup'] = true;
							$permissions['modifyGroup'] = true;
							$permissions['removeGroup'] = true;
						}
						if(!$permissions['removeGroup']) {
							unset($buttons['delete']);
						}

						if($directory['locked']) {
							$buttons = [];
						}
					} else {
						$permissions = $this->getAuthAllPermissions($request['directory']);
					}
				}
				if(empty($request['action'])){
					unset($buttons['submitsend']);
				}
		}
		return $buttons;
	}

	/**
	 * Page Display
	 */
	public function myShowPage() {
		if(!function_exists('core_users_list')) {
			return _("Module Core is disabled. Please enable it");
		}
		$module_hook = moduleHook::create();
		$mods = $this->FreePBX->Hooks->processHooks();
		$sections = [];
		$errors = [];
		$users = [];
		foreach($mods as $mod => $contents) {
			if(empty($contents)) {
				continue;
			}

			if(is_array($contents)) {
				foreach($contents as $content) {
					if(!isset($sections[$content['rawname']])) {
						$sections[$content['rawname']] = ["title" => $content['title'], "rawname" => $content['rawname'], "content" => $content['content']];
					} else {
						$sections[$content['rawname']]['content'] .= $content['content'];
					}
				}
			} else {
				if(!isset($sections[$mod])) {
					$sections[$mod] = ["title" => ucfirst(strtolower((string) $mod)), "rawname" => $mod, "content" => $contents];
				} else {
					$sections[$mod]['content'] .= $contents;
				}
			}
		}
		$request = freepbxGetSanitizedRequest();
		$action = !empty($request['action']) ? $request['action'] : '';
		$html = '';

		switch($action) {
			case 'adddirectory':
			case 'showdirectory':
				if($action == "showdirectory") {
					$directory = $this->getDirectoryByID($request['directory']);
					$class = 'FreePBX\modules\Userman\Auth\\'.$directory['driver'];
					$a = $class::getInfo($this, $this->FreePBX);
					$auth = $directory['driver'];
					if(!empty($a)) {
						$auths[$auth] = $a;
						$directory['config']['id'] = $request['directory'];
						$auths[$auth]['config'] = $class::getConfig($this, $this->FreePBX, $directory['config']);
					}
				} else {
					$directory = ['active' => true];
					$auths = [];
					foreach($this->getDirectoryDrivers() as $auth) {
						$class = 'FreePBX\modules\Userman\Auth\\'.$auth;
						$a = $class::getInfo($this, $this->FreePBX);
						if(!empty($a)) {
							$auths[$auth] = $a;
							$auths[$auth]['config'] = $class::getConfig($this, $this->FreePBX, []);
						}
					}
				}

				$html .= load_view(__DIR__.'/views/directories.php', ['auths' => $auths, 'config' => $directory]);
			break;
			case 'addgroup':
			case 'showgroup':

				$module_list = $this->getModuleList();
				uasort($module_list, fn($a, $b) => strnatcmp((string) $a['name'],(string) $b['name']));
				$landing_page_list = $module_list;
				unset($landing_page_list[99],$landing_page_list[999]);

				if($action == "showgroup") {
					$group = $this->getGroupByGID($request['group']);
					$directory = $group['auth'];
				} else {
					$group = [];
					$directory = $_GET['directory'];
				}
				$dir = $this->getDirectoryByID($directory);
				$permissions = $this->getAuthAllPermissions($dir['id']);
				if((empty($group) || !empty($group['local'])) && !empty($directory['config']['localgroups'])) {
					$permissions['addGroup'] = true;
					$permissions['modifyGroup'] = true;
					$permissions['removeGroup'] = true;
				}
				$users = $this->getAllUsers($directory);
				$mods = $this->getGlobalSettingByGID($request['group'] ?? '','pbx_modules');
				$pbx_landing = $this->getGlobalSettingByGID($request['group'] ?? '','pbx_landing');
				$pbx_landing = !empty($pbx_landing) ? $pbx_landing : 'index';
				$html .= load_view(
					__DIR__.'/views/groups.php',
					["group" => $group, "pbx_modules" => empty($group) ? [] : (!empty($mods) ? $mods : []), "pbx_low" => empty($group) ? '' : $this->getGlobalSettingByGID($request['group'],'pbx_low'), "pbx_high" => empty($group) ? '' : $this->getGlobalSettingByGID($request['group'],'pbx_high'), "pbx_login" => empty($group) ? false : $this->getGlobalSettingByGID($request['group'],'pbx_login'), "pbx_admin" => empty($group) ? false : $this->getGlobalSettingByGID($request['group'],'pbx_admin'), "pbx_landing" => $pbx_landing, "brand" => $this->brand, "users" => $users, "modules" => $module_list, "sections" => $sections, "message" => $this->message, "permissions" => $permissions, "locked" => $dir['locked'], "directory" => $directory, "landing_page_list" => $landing_page_list]
				);
			break;
			case 'showuser':
			case 'adduser':
				if($action == 'showuser' && !empty($request['user'])) {
					$user = $this->getUserByID($request['user']);
					$assigned = $this->getGlobalSettingByID($request['user'],'assigned');
					$assigned = !(empty($assigned)) ? $assigned : [];
					$default = $user['default_extension'];
					$directory = $user['auth'];
					$usage_html = $this->FreePBX->View->destinationUsage("ext-fax,$request[user],1");
				} else {
					$user = [];
					$assigned = [];
					$default = null;
					$directory = $_GET['directory'];
					$usage_html = '';
				}
				$dir = $this->getDirectoryByID($directory);
				$groups = $this->getAllGroups($directory);
				$extrauserdetails = $this->getExtraUserDetailsDisplay($user);
				$fpbxusers = [];
				$dfpbxusers = [];
				$cul = [];
				foreach($this->FreePBX->Core->listUsers() as $list) {
					$cul[$list[0]] = ["name" => $list[1], "vmcontext" => $list[2]];
				}
				foreach($cul as $e => $u) {
					$fpbxusers[] = ["ext" => $e, "name" => $u['name'], "selected" => in_array($e,$assigned)];
				}

				$module_list = $this->getModuleList();
				uasort($module_list, fn($a, $b) => strnatcmp((string) $a['name'],(string) $b['name']));
				$landing_page_list = $module_list;
				unset($landing_page_list[99],$landing_page_list[999]);

				$iuext = $this->getAllInUseExtensions();
				$dfpbxusers[] = ["ext" => 'none', "name" => 'none', "selected" => false];
				foreach($cul as $e => $u) {
					if($e != $default && in_array($e,$iuext)) {
						continue;
					}
					$dfpbxusers[] = ["ext" => $e, "name" => $u['name'], "selected" => ($e == $default)];
				}
				$pbx_landing = $this->getGlobalSettingByID($request['user'] ?? null,'pbx_landing',true);
				$pbx_landing = !empty($pbx_landing) ? $pbx_landing : 'index';

				$html .= load_view(
					__DIR__.'/views/users.php',
					array(
						"users" => $users,
						"groups" => $groups,
						"dgroups" => $this->getDefaultGroups($directory),
						"sections" => $sections,
						"pbx_modules" => empty($request['user']) ? array() : $this->getGlobalSettingByID($request['user'],'pbx_modules'),
						"pbx_low" => empty($request['user']) ? '' : $this->getGlobalSettingByID($request['user'],'pbx_low'),
						"pbx_high" => empty($request['user']) ? '' : $this->getGlobalSettingByID($request['user'],'pbx_high'),
						"pbx_landing" => $pbx_landing,
						"pbx_login" => empty($request['user']) ? false : $this->getGlobalSettingByID($request['user'],'pbx_login',true),
						"pbx_admin" => empty($request['user']) ? false : $this->getGlobalSettingByID($request['user'],'pbx_admin',true),
						"sngConnect_enabled" => empty($request['user']) ? false : $this->getModuleSettingByID($request['user'],'sangomaconnect',"enable"),
						"modules" => $module_list,
						"brand" => $this->brand,
						"dfpbxusers" => $dfpbxusers,
						"fpbxusers" => $fpbxusers,
						"user" => $user,
						"message" => $this->message,
						"permissions" => $this->getAuthAllPermissions($directory),
						"extrauserdetails" => $extrauserdetails,
						"locked" => $dir['locked'],
						"directory" => $directory,
						"usage_html" => $usage_html,
						"landing_page_list" => $landing_page_list
					)
				);
			break;
			case 'adducptemplate':
			case 'showucptemplate':
				if($action == "showucptemplate" && !empty($request['template'])) {
					$template = $this->getTemplateById($request['template']);
				} else {
					$template = [];
				}
				$html .= load_view(
					__DIR__.'/views/ucptemplates.php',
					['template' => $template, 'users'=>$this->getAllUsers()]
				);
			break;
			case 'showcallactivitygroup': 
			case 'addcallactivitygroup':
				if($action == "showcallactivitygroup" && !empty($request['callactivitygroup'])) {
					$callactivitygroup = $this->getCallActivityGroupById($request['callactivitygroup']);
				} else {
					$callactivitygroup = [];
				}
				$html .= load_view(
					dirname(__FILE__).'/views/call_activity_group.php',
					array(
						'callactivitygroup' => $callactivitygroup,
						'users'=>$this->getAllUsers(),
						"isCallActivityEnabled" => $this->FreePBX->Config()->get('USERMAN_ENABLE_CALL_ACTIVITY_GROUPS'),
						"callActivityUserLimit" => $this->FreePBX->Config()->get('USERMAN_CALL_ACTIVITY_GRP_USER_LIMIT'),
					)
				);
			break;
			case 'showmembers':
				$members = $this->getallMemberOfTemplate($request['template']);
				$template = $this->getTemplateById($request['template']);
				//lets change the hasupdated to 0
				$sql = "UPDATE userman_ucp_templates SET `hasupdated`=0 Where id=:id";
				$sth = $this->db->prepare($sql);
				$sth->execute([':id' => $request['template']]);
				$html .= load_view(__DIR__.'/views/templatemembers.php', ['members'=>$members, 'templateid'=>$request['template'], 'name'=>$template['templatename']]);
				break;
			default:
				$users = $this->getAllUsers();
				$groups = $this->getAllGroups();
				$auths = [];
				foreach($this->getDirectoryDrivers() as $auth) {
					$class = 'FreePBX\modules\Userman\Auth\\'.$auth;
					$a = $class::getInfo($this, $this->FreePBX);
					if(!empty($a)) {
						$auths[$auth] = $a;
					}
				}
				$directories = $this->getAllDirectories(true);
				$directories = array_values(array_filter($directories['directories'], [$this, 'isDirectoryVisibleInUi']));
				$activedirectorycount = 0;
				foreach ($directories as $d) {
					if (!empty($d['active'])) {
						$activedirectorycount++;
					}
				}
				$dirwarn = '';
				if($activedirectorycount === 0){
					$dirwarn = '<div class="alert alert-warning" role="alert"><strong>'._("Warning")."</strong>: "._("You have no directories enabled. This will affect users ability to use features that require a login").'</div>';
				}
				$directoryMap = [];
				foreach($directories as $directory) {
					$directoryMap[$directory['id']]['name'] = $directory['name'];
					$directoryMap[$directory['id']]['driver'] = $directory['driver'];
					$directoryObject = $this->getDirectoryObjectByID($directory['id']);
					$directoryMap[$directory['id']]['permissions'] = $directoryObject ? $directoryObject->getPermissions() : [];
				}
				$mailtype = $this->getGlobalsetting('mailtype');
				$mailtype = $mailtype === 'html' ? 'html' : 'text';
				$emailbody = $this->getGlobalsetting('emailbody');
				$emailsubject = $this->getGlobalsetting('emailsubject');
				$hostname = $this->getGlobalsetting('hostname');
				$autoEmail = $this->getGlobalsetting('autoEmail');
				$autoEmail = is_null($autoEmail) ? true : $autoEmail;
				$remoteips = $this->getConfig('remoteips');
				$remoteips = is_array($remoteips) ? implode(",", $remoteips) : "";
				$templatecreatorid = $this->getTemplateCreator();
				$allgenratebutton = false;
				if($templatecreatorid ==false){
					$allgenratebutton = true;
				}
				$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https" : "http";
				$host = $protocol.'://'.$_SERVER["SERVER_NAME"];
				$directoryOneId = "";
                if((is_countable($directories) ? count($directories) : 0) == 1){
                    foreach($directories as $dirone){
                        $directoryOneId = $dirone["id"];
                    }
                }
				$pwdsettings = $this->getConfig('pwdSettings');
				if(empty($pwdsettings)){
					$this->setDefaultPwdSettings();
				}
				$passwordReminder = ['forcePasswordReset' => $this->pwdExpReminder()->getSettings('forcePasswordReset'), 'passwordExpiryReminder' => $this->pwdExpReminder()->getSettings('passwordExpiryReminder'), 'passwordExpirationDays' => $this->pwdExpReminder()->getSettings('passwordExpirationDays'), 'passwordExpiryReminderDays' => $this->pwdExpReminder()->getSettings('passwordExpiryReminderDays'), 'errors' => $errors];

				$html .= load_view(
					dirname(__FILE__).'/views/welcome.php',
					[	
						"directoryMap" => $directoryMap,
						"directories" => $directories,
						"directoryOneId" => $directoryOneId,
						"auths" => $auths,
						"hostname" => $hostname,
						"host" => $host,
						"autoEmail" => $autoEmail,
						"remoteips" => $remoteips,
						"sync" => $this->getConfig("sync"),
						"authtype" => $this->getConfig("auth"),
						"auths" => $auths,
						"brand" => $this->brand,
						"groups" => $groups,
						"users" => $users,
						"sections" => $sections,
						"message" => $this->message,
						"emailbody" => $emailbody,
						"emailsubject" => $emailsubject,
						"mailtype" => $mailtype,
						"dirwarn" => $dirwarn,
						"allgenratebutton" => $allgenratebutton,
						"pwdSettings" => $this->getConfig('pwdSettings'),
						"passwordReminder" => $passwordReminder,
						"isCallActivityEnabled" => $this->FreePBX->Config()->get('USERMAN_ENABLE_CALL_ACTIVITY_GROUPS'), 
					]
				);
			break;
		}

		return $html;
	}

	public function setDefaultPwdSettings(){
		$pwdSettings = ['pwd_length_enable' 	=> "no", 'pwd_length_value' 		=> 8, 'pwd_uppercase_enable'	=> "no", 'pwd_uppercase_value'	=> 1, 'pwd_lowercase_enable' 	=> "no", 'pwd_lowercase_value'	=> 1, 'pwd_numeric_enable' 	=> "no", 'pwd_numeric_value' 	=> 1, 'pwd_special_enable'	=> "no", 'pwd_special_value' 	=> 1, 'pwd_punctuation_enable'=> "no", 'pwd_punctuation_value' => 1, 'pwd_threshold_enable'	=> "no", 'pwd_threshold_value' 	=> 4];
		$this->setConfig("pwdSettings", json_encode($pwdSettings));		
	}

	public function getExtraUserDetailsDisplay($user) {
		$mods = $this->FreePBX->Hooks->processHooks($user);
		$final = [];
		foreach($mods as $mod) {
			foreach($mod as $item) {
				$final[] = $item;
			}
		}
		return $final;
	}

	/**
	 * Get List of Menu items from said Modules
	 */
	private function getModuleList() {
		$amp_conf = [];
  $active_modules = $this->FreePBX->Modules->getActiveModules();
		$module_list = [];
		if(is_array($active_modules)){
			$dis = ($this->FreePBX->Config->get('AMPEXTENSIONS') == 'deviceanduser')?_("Add Device"):_("Add Extension");
			$active_modules['au']['items'][] = ['name' => _("Apply Changes Bar"), 'display' => '99'];
			$active_modules['au']['items'][] = ['name' => $dis, 'display' => '999'];

			foreach($active_modules as $key => $module) {
				//create an array of module sections to display
				if (isset($module['items']) && is_array($module['items'])) {
					foreach($module['items'] as $itemKey => $item) {
						$listKey = (!empty($item['display']) ? $item['display'] : $itemKey);
						if(isset($item['rawname'])) {
							$item['rawname'] = $module['rawname'];
							modgettext::push_textdomain($module['rawname']);
						}
						$item['name'] = _($item['name']);
						$module_list[ $listKey ] = $item;
						if(isset($item['rawname'])) {
							modgettext::pop_textdomain();
						}
					}
				}
			}
		}

		// extensions vs device/users ... module_list setting
		if (isset($amp_conf["AMPEXTENSIONS"]) && ($amp_conf["AMPEXTENSIONS"] == "deviceanduser")) {
			unset($module_list["extensions"]);
		} else {
			unset($module_list["devices"]);
			unset($module_list["users"]);
		}
		unset($module_list['ampusers']);
		return $module_list;
	}

	/**
	 * Ajax Request
	 * @param string $req     The request type
	 * @param string $setting Settings to return back
	 */
	public function ajaxRequest($req, &$setting){
		switch($req){
			case "pwdTest":
			case "getGuihookInfo":
			case "makeDefault":
			case "getDirectories":
			case "getUsers":
			case "getGroups":
			case "getuserfields":
			case "updateGroupSort":
			case "updateDirectorySort":
			case "updatePassword":
			case "delete":
			case "email":
			case "getUcpTemplates":
			case "getCallActivityGroups":
			case "redirectUCP":
			case "generatetemplatecreator":
			case "deletetemplatecreator":
			case "rebuildtemplate":
				return true;
			break;
			case "setlocales":
				$setting['changesession'] = true;
				return true;
			break;
			case "auth":
				$ips = $this->getConfig('remoteips');
				$remoteIp = $this->getRemoteClientIp();
				if(empty($ips) || !is_array($ips) || $remoteIp === '' || !in_array($remoteIp, $ips, true)) {
					return false;
				}
				if(!$this->isValidRemoteAuthRequest()) {
					return false;
				}
				$setting['authenticate'] = false;
				$setting['allowremote'] = true;
				return true;
			break;
			case 'checkPasswordReminder':
			case 'resetAdminPasswordWithToken':
				$setting['authenticate'] = false;
				return true;
			default:
				return false;
			break;
		}
	}

	/**
	 * Handle AJAX
	 */
	public function ajaxHandler(){
		$request = freepbxGetSanitizedRequest();
		switch($request['command']){
			case "pwdTest":
				return $this->password_policies($_POST['pwd']);
			break;
			case "setlocales":
				if(!empty($_SESSION['AMP_user']->id) && !empty($request['id']) && ($_SESSION['AMP_user']->id == $request['id'])) {
					$_SESSION['AMP_user']->lang = !empty($request['language']) ? $request['language'] : $this->getLocaleSpecificSettingByUID($request['id'],"language");
					$_SESSION['AMP_user']->tz = !empty($request['timezone']) ? $request['timezone'] : $this->getLocaleSpecificSettingByUID($request['id'],"timezone");
					$_SESSION['AMP_user']->timeformat = !empty($request['timeformat']) ? $request['timeformat'] : $this->getLocaleSpecificSettingByUID($request['id'],"timeformat");
					$_SESSION['AMP_user']->dateformat = !empty($request['dateformat']) ? $request['dateformat'] : $this->getLocaleSpecificSettingByUID($request['id'],"dateformat");
					$_SESSION['AMP_user']->datetimeformat = !empty($request['datetimeformat']) ? $request['datetimeformat'] : $this->getLocaleSpecificSettingByUID($request['id'],"datetimeformat");
				}
				return ["status" => true];
			break;
			case "getGuihookInfo":
				$directory = $this->getDirectoryByID($request['directory']);
				$users = $this->getAllUsers($directory['id']);
				$groups = $this->getAllGroups($directory['id']);
				$permissions = $this->getAuthAllPermissions($directory['id']);
				return ["status" => true, "users" => $users, "groups" => $groups, "permissions" => $permissions];
			break;
			case "makeDefault":
				$newid = $request['id'] ?? null;
				if (is_numeric($newid)) {
					$this->setDefaultDirectory($request['id']);
					$return = ["status" => true, 'message'=> _('Directory update successful')];
				} else {
					$return = ["status" => false, 'message'=> _('The Directory ID is not valid!')];
				}
				return $return;
			break;
			case "redirectUCP":
				if(!empty($request['id']) && $request['key'] != 'false') {
					$uID = $this->getUidFromUnlockkey($request['key']);
					if(!empty($uID)) {
						$ret = $this->updateUserUcpByTemplate($uID, $request['id']);
						return ["status" => true];
					}
					return ["status" => false, 'message' => _('Please Generate Generic Template to View /Edit Template')];
				}else if(!empty($request['id']) && $request['key'] == 'false') {
					$uID = $this->getTemplateCreator();
					$key = $this->getUnlockKeyTemplateCreator();
					if($uID != false) {
						$ret = $this->updateUserUcpByTemplate($uID, $request['id']);
						return ["status" => true, 'key'=>$key];
					}
					return ["status" => false, 'message' => ('Please Create Generic Template to View /Edit Template')];
				}else {
					return ["status" => false, 'message' => _('Please Create Generic Template to View /Edit Template')];
				}
			break;
			case "rebuildtemplate":
				if(!empty($request['templateid'])){
					return $this->rebuildtemplate($request['templateid']);
				}else {
					return ['status'=>false,'message' => _('TemplateID not valid')];
				}
			break;
			case "getDirectories":
				$filter = isset($request['directoryFilter']) ? $request['directoryFilter'] : '';
				$directories = $this->getAllDirectories(false, $filter);
				return array_values(array_filter($directories, [$this, 'isDirectoryVisibleInUi']));
			break;
			case "auth":
				$username = isset($request['username']) ? (string) $request['username'] : '';
				$password = $request['password'] ?? '';
				$remoteIp = $this->getRemoteClientIp();
				if($username === '' || $password === '') {
					$this->applyRemoteAuthBackoff(1);
					$this->logRemoteAuthAttempt($username, $remoteIp, false, 'missing_credentials');
					return ["status" => false];
				}
				if($this->isRemoteAuthRateLimited($remoteIp, $username)) {
					$this->applyRemoteAuthBackoff(self::REMOTE_AUTH_MAX_ATTEMPTS);
					$this->logRemoteAuthAttempt($username, $remoteIp, false, 'rate_limited');
					return ["status" => false];
				}
				$out = $this->checkCredentials($username, $password);
				if($out) {
					$this->clearRemoteAuthFailures($remoteIp, $username);
					$this->logRemoteAuthAttempt($username, $remoteIp, true);
					return ["status" => true];
				}
				$attempts = $this->recordRemoteAuthFailure($remoteIp, $username);
				$this->applyRemoteAuthBackoff($attempts);
				$reason = ($attempts >= self::REMOTE_AUTH_MAX_ATTEMPTS) ? 'lockout' : 'invalid_credentials';
				$this->logRemoteAuthAttempt($username, $remoteIp, false, $reason);
				return ["status" => false];
			break;
			case "updateDirectorySort":
				$sort = json_decode(htmlspecialchars_decode((string) $request['sort']),true, 512, JSON_THROW_ON_ERROR);
				$sql = "UPDATE ".$this->directoryTable." SET `order` = ? WHERE `id` = ?";
				$sth = $this->db->prepare($sql);

				foreach($sort as $order => $gid) {
					$sth->execute([$order, $gid]);
				}
				return ["status" => true];
			case "updateGroupSort":
				$sort = json_decode(htmlspecialchars_decode((string) $request['sort']),true, 512, JSON_THROW_ON_ERROR);
				$sql = "UPDATE ".$this->groupTable." SET `priority` = ? WHERE `id` = ?";
				$sth = $this->db->prepare($sql);
				foreach($sort as $order => $gid) {
					$sth->execute([$order, $gid]);
				}
				return ["status" => true];
			case "getUsers":
				$directory = !empty($_GET['directory']) ? $_GET['directory'] : '';
				return $this->getAllUsers($directory);
			case "getGroups":
				$directory = !empty($_GET['directory']) ? $_GET['directory'] : '';
				return $this->getAllGroups($directory);
			case "getUcpTemplates":
				return $this->getAllUcpTemplates();
			case "getCallActivityGroups":
				return $this->getAllCallActivityGroups();
			case "deletetemplatecreator":
				return $this->deletetemplatecreator();
			case "generatetemplatecreator":
				return $this->generatetemplatecreator();
			case "email":
				//FREEPBX-15304 Send email to multiple selected users only sends to the first
				$sendmail = false;
				$maillist = [];
				foreach($_REQUEST['extensions'] as $ext){
					$user = $this->getUserbyID($ext);
					if(!empty($user)) {
						$this->sendWelcomeEmail($user['id']);
						$sendmail = true;
						$maillist[] = $user['username'];
					}
				}
				if($sendmail){
					$list = implode(",",$maillist);
					return ['status' => true, "message" => sprintf(_("Email Sent to users: %s"), $list)];
				}
				return ['status' => false, "message" => _("Invalid User")];

			break;
			case "getuserfields":
				if(empty($request['id'])){
					print json_encode(_("Error: No id provided"), JSON_THROW_ON_ERROR);
				}else{
					$user = $this->getUserByID($request['id']);
					return $user;
				}
			break;
			case "updatePassword":
				$uid = $request['id'];
				$newpass = $request['newpass'];
				$isSelf = ((string) $_SESSION['AMP_user']->id === (string) $uid) ? true : false;
				$isAdmin = !empty($_SESSION['AMP_user']) && is_object($_SESSION['AMP_user']) && method_exists($_SESSION['AMP_user'], 'getSections') && in_array('*', (array) $_SESSION['AMP_user']->getSections(), true);
				if (!$isSelf && !$isAdmin) {
					return ['status' => false, 'type' => 'danger', 'message' => _('Permission denied')];
				}
				$extra = [];
				$user = $this->getUserByID($uid);
				if (empty($user)) {
					return ['status' => false, 'message' => _('Invalid User')];
				}
				return $this->updateUser($uid, $user['username'], $user['username'], $user['default_extension'], $user['description'], $extra, $newpass);
			break;
			case 'delete':
				switch ($_REQUEST['type']) {
					case 'groups':
						$ret = [];
						foreach($_REQUEST['extensions'] as $ext){
							$ret[$ext] = $this->deleteGroupByGID($ext);
						}
						return ['status' => true, 'message' => $ret];
					break;
					case 'users':
						$ret = [];
						foreach($_REQUEST['extensions'] as $ext){
							$ret[$ext] = $this->deleteUserByID($ext);
						}
						return ['status' => true, 'message' => $ret];
					break;
					case 'directories':
						$ret = [];
						foreach($_REQUEST['extensions'] as $ext){
							$ret[$ext] = $this->deleteDirectoryByID($ext);
						}
						return ['status' => true, 'message' => $ret];
					break;
					case 'ucptemplates':
						$ret = [];
						foreach($_REQUEST['extensions'] as $ext){
							$ret[$ext] = $this->deleteUcpTemplateByID($ext);
						}
						return ['status' => true, 'message' => $ret];
					break;
					case 'call_activity_groups':
						$ret = array();
						$extensions = filter_input(INPUT_POST, 'extensions', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
						if (is_array($extensions)){
							foreach($extensions as $ext){
								$ret[$ext] = $this->deleteCallActivityGroupByID($ext);
							}
							return array('status' => true, 'message' => $ret);
						}
						return array('status' => false, 'message' => 'sanitization error');
					break;
				}
			break;
			case 'checkPasswordReminder':
				return $this->pwdExpReminder()->checkPasswordReminder($_REQUEST);
			case 'resetAdminPasswordWithToken':
				return $this->pwdExpReminder()->resetAdminPasswordWithToken($_REQUEST);
			default:
				echo json_encode(_("Error: You should never see this"), JSON_THROW_ON_ERROR);
			break;
		}
	}

	/**
	 * Registers a hookable call
	 *
	 * This registers a global function to a hook action
	 *
	 * @param string $action Hook action of: addUser,updateUser or delUser
	 * @return bool
	 */
	public function registerHook($action,$function) {
		$this->registeredFunctions[$action][] = $function;
		return true;
	}

	private function loadActiveDirectories() {
		$directories = $this->getAllDirectories();
		foreach($directories as $directory) {
			try {
				if(file_exists(__DIR__."/functions.inc/auth/modules/".$directory['driver'].".php")) {
					$class = 'FreePBX\modules\Userman\Auth\\'.$directory['driver'];
					if(!class_exists($class)) {
						include(__DIR__."/functions.inc/auth/modules/".$directory['driver'].".php");
					}
					$o = $this->getDirectoryByID($directory['id']);
					$o['config']['id'] = $directory['id'];
					$this->directories[$directory['id']] = new $class($this, $this->FreePBX, $o['config']);
				}
			} catch(\Exception $e) {
				dump($e->getMessage());
			}
		}
		$class = GlobalAuth::class;
		if(!class_exists($class)) {
			include(__DIR__."/functions.inc/auth/Global.php");
		}
		$this->globalDirectory = new $class($this, $this->FreePBX);
	}

	public function getAllDirectories($withactivecount = false, $driverFilter = '') {
		$sql = "SELECT * FROM ".$this->directoryTable." ORDER BY `order`";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$directories = $sth->fetchAll(PDO::FETCH_ASSOC);
		$count = 0;
		$filter = is_string($driverFilter) ? trim($driverFilter) : '';
		if ($filter !== '') {
			$filter = strtolower($filter);
		}
		foreach($directories as $key => $d) {
			if ($filter !== '') {
				$driver = isset($d['driver']) ? strtolower($d['driver']) : '';
				if ($driver !== $filter) {
					unset($directories[$key]);
					continue;
				}
			}
			$directories[$key]['config'] = $this->getConfig("auth-settings",$d['id']);
			if($directories[$key]['active'] == 1){
				$count++;
			}
		}
		$directories = array_values($directories);
		if($withactivecount){
			return ['active' => $count, 'directories' => $directories];
		}
		return $directories;
	}

	/**
	 * Whether a directory should appear in User Management UI lists.
	 * Hides SCIM directories when PBX SAML is missing, unlicensed, or expired.
	 *
	 * @param array $directory Directory row
	 * @return bool
	 */
	private function isDirectoryVisibleInUi(array $directory) {
		if (empty($directory['driver']) || strcasecmp((string) $directory['driver'], 'Scim') !== 0) {
			return true;
		}
		$class = 'FreePBX\modules\Userman\Auth\Scim';
		if (!class_exists($class)) {
			$file = __DIR__.'/functions.inc/auth/modules/Scim.php';
			if (!file_exists($file)) {
				return false;
			}
			include $file;
		}
		if (!class_exists($class) || !is_callable([$class, 'getInfo'])) {
			return false;
		}
		return !empty($class::getInfo($this, $this->FreePBX));
	}

	/**
	 * Get All Users
	 *
	 * Get a List of all User Manager users and their data
	 *
	 * @return array
	 */
	public function getAllUsers($directory=null) {
		if(!empty($directory)) {
			$users = $this->directories[$directory]->getAllUsers();
		} else {
			$users = $this->globalDirectory->getAllUsers();
		}
		return $users;
	}

	/**
	* Get All Groups
	*
	* Get a List of all User Manager users and their data
	*
	* @return array
	*/
	public function getAllGroups($directory=null) {
		if (!empty($directory) && empty($this->directories[$directory])) {
			throw new Exception("Please ask for a valid directory");
		}

		if(!empty($directory)) {
			$groups = $this->directories[$directory]->getAllGroups();
		} else {
			$groups = $this->globalDirectory->getAllGroups();
		}
		return $groups;
	}

	/** Get Default Groups
	 *
	 * Get a list of all default groups
	 *
	 * @return array
	 */
	public function getDefaultGroups($directory=null) {
		if(!empty($directory)) {
			$groups = $this->directories[$directory]->getDefaultGroups();
		} else {
			$groups = $this->globalDirectory->getDefaultGroups();
		}
		return is_array($groups) ? $groups : [];
	}

	/**
	 * Get all Users as contacts
	 *
	 * @return array
	 */
	public function getAllContactInfo($directory=null) {
		if(!empty($directory)) {
			$users = $this->directories[$directory]->getAllContactInfo();
		} else {
			$users = $this->globalDirectory->getAllContactInfo();
		}
		return $users;
	}

	/**
	 * Get additional contact information from other modules that may hook into Userman
	 * @param array $user The User Array
	 */
	public function getExtraContactInfo($user) {
		$mods = $this->FreePBX->Hooks->processHooks($user);
		foreach($mods as $mod) {
			if(!empty($mod) && is_array($mod)) {
				$user = array_merge($user, $mod);
			}
		}
		return $user;
	}

	/**
	 * Get User Information by the Default Extension
	 *
	 * This gets user information from the user which has said extension defined as it's default
	 *
	 * @param string $extension The User (from Device/User Mode) or Extension to which this User is attached
	 * @return bool
	 */
	public function getUserByDefaultExtension($extension, $directory=null) {
		if(!empty($directory)) {
			$user = $this->directories[$directory]->getUserByDefaultExtension($extension);
		} else {
			$user = $this->globalDirectory->getUserByDefaultExtension($extension);
		}
		return $user;
	}

	/**
	 * Get User Information by Username
	 *
	 * This gets user information by username
	 *
	 * @param string $username The User Manager Username
	 * @return bool
	 */
	public function getUserByUsername($username, $directory=null, $extraInfo = true) {
		if(!empty($directory)) {
			$user = $this->directories[$directory]->getUserByUsername($username, $extraInfo);
		} else {
			$user = $this->globalDirectory->getUserByUsername($username, $extraInfo);
		}
		return $user;
	}

	/**
	* Get User Information by Username
	*
	* This gets user information by username
	*
	* @param string $username The User Manager Username
	* @return bool
	*/
	public function getGroupByUsername($groupname, $directory=null) {
		if(!empty($directory)) {
			$user = $this->directories[$directory]->getGroupByUsername($groupname);
		} else {
			$user = $this->globalDirectory->getGroupByUsername($groupname);
		}
		return $user;
	}

	/**
	* Get User Information by Email
	*
	* This gets user information by Email
	*
	* @param string $email The User Manager Email Address
	* @return bool
	*/
	public function getUserByEmail($email, $directory=null, $extraInfo = true) {
		if(!empty($directory)) {
			$user = $this->directories[$directory]->getUserByEmail($email, $extraInfo);
		} else {
			$user = $this->globalDirectory->getUserByEmail($email, $extraInfo);
		}
		return $user;
	}


	public function getAllUsersByEmail($email, $directory=null, $extraInfo= array()) {
		if(!empty($directory)) {
				$user = $this->directories[$directory]->getAllUsersByEmail($email, $extraInfo);
		} else {
				$user = $this->globalDirectory->getAllUsersByEmail($email, $extraInfo);
		}
		return $user;
	}
	/**
	 * Get User Information by User ID
	 *
	 * This gets user information by User Manager User ID
	 *
	 * @param string $id The ID of the user from User Manager
	 * @return bool
	 */
	public function getUserByID($id, $extraInfo = true) {
		$user = $this->globalDirectory->getUserByID($id, $extraInfo);
		return $user;
	}

	/**
	* Get User Information by User ID
	*
	* This gets user information by User Manager User ID
	*
	* @param string $id The ID of the user from User Manager
	* @return bool
	*/
	public function getGroupByGID($gid) {
		return $this->globalDirectory->getGroupByGID($gid);
	}

	/**
	 * Get all Groups that this user is a part of
	 * @param int $uid The User ID
	 */
	public function getGroupsByID($uid) {
		return $this->globalDirectory->getGroupsByID($uid);
	}

	/**
	 * Get User Information by Username
	 *
	 * This gets user information by username.
	 * !!This should never be called externally outside of User Manager!!
	 *
	 * @param string $id The ID of the user from User Manager
	 * @return array
	 */
	public function deleteUserByID($id) {
		if(!is_numeric($id)) {
			throw new Exception(_("ID was not numeric"));
		}
		set_time_limit(0);
		// Get user before delete so we can delete linked extension for SCIM dirs if configured
		$userBeforeDelete = $this->getUserByID($id, false);
		$extensionToDelete = null;
		if (!empty($userBeforeDelete['default_extension']) && $userBeforeDelete['default_extension'] !== 'none'
			&& !empty($userBeforeDelete['auth'])) {
			$dir = $this->getDirectoryByID($userBeforeDelete['auth']);
			if (!empty($dir['driver']) && $dir['driver'] === 'Scim'
				&& !empty($dir['config']['deleteextensiondeprovision'])) {
				$extensionToDelete = $userBeforeDelete['default_extension'];
			}
		}

		$status = $this->globalDirectory->deleteUserByID($id);
		if(!$status['status']) {
			return $status;
		}

		if (!empty($extensionToDelete) && $this->FreePBX->Core) {
			try {
				$this->FreePBX->Core->delUser($extensionToDelete);
			} catch (\Exception $e) {
				// Log but do not fail the user deletion
			}
		}

		if ($this->FreePBX->Modules->checkStatus('sangomartapi')) {
			$sql = "DELETE FROM restapps_rtapi_conferences WHERE userman_id = ?";
			$sth = $this->db->prepare($sql);
			try {
				$sth->execute([$id]);
			} catch(Exception) {}
		}
		//delete the templatecreator 
		$key = $this->getConfig('unlockkey','templatecreator');
		$uid = $this->getConfig($key,'templatecreator');
		if($uid == $id){
			//remove unlockkey
			$this->delConfig('unlockkey','templatecreator');
			$this->delConfig($key,'templatecreator');
		}
		$this->callHooks('delUser',$status);
		$this->delUser($id,$status);
		$this->delConfig('template_id', $id);
		return $status;
	}

	/**
	 * Delete a Group by it's ID
	 * @param int $gid The group ID
	 */
	public function deleteGroupByGID($gid) {
		if(!is_numeric($gid)) {
			throw new Exception(_("GID was not numeric"));
		}
		set_time_limit(0);
		$data = $this->getGroupByGID($gid);
		$status = $this->globalDirectory->deleteGroupByGID($gid);
		if(!$status['status']) {
			return $status;
		}
		$this->callHooks('delGroup',$data);
		$this->delGroup($gid,$data);
		return $status;
	}

	public function lockDirectory($id) {
		$sql = "UPDATE ".$this->directoryTable." SET `locked` = 1 WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
	}

	public function unlockDirectory($id) {
		$sql = "UPDATE ".$this->directoryTable." SET `locked` = 0 WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
	}

	/**
	 * Sets the default directory
	 * @method setDefaultDirectory
	 * @param  integer              $id The directory ID
	 */
	public function setDefaultDirectory($id) {
		$sql = "UPDATE ".$this->directoryTable." SET `default` = 0";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$sql = "UPDATE ".$this->directoryTable." SET `default` = 1 WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
	}

	public function getDefaultDirectory() {
		$sql = "SELECT id FROM ".$this->directoryTable." WHERE `default` = 1";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$dir = $sth->fetch(PDO::FETCH_ASSOC);
		if(empty($dir)) {
			$sql = "SELECT id FROM ".$this->directoryTable." WHERE `driver` = 'Freepbx' ORDER BY `order` LIMIT 1";
			$sth = $this->db->prepare($sql);
			$sth->execute();
			$dir = $sth->fetch(PDO::FETCH_ASSOC);
			if(empty($dir)) {
				$dir = ["id" => $this->addDirectory('Freepbx', _("PBX Internal Directory"), true, [])];
				$this->addDefaultGroupToDirectory($dir['id']);
			} else {
				$this->setDefaultDirectory($dir['id']);
			}
		}
		return !empty($dir['id']) ? $this->getDirectoryByID($dir['id']) : false;
	}

	public function addDefaultGroupToDirectory($dirid) {
		$obj = $this->getDirectoryObjectByID($dirid);
		$dir = $this->getDirectoryByID($dirid);
		if (!$obj) {
			return false;
		}
		$groups = $obj->getAllGroups();
		if(empty($groups)) {
			$users = $obj->getAllUsers();
			$allUsers = [];
			foreach($users as $u) {
				$allUsers[] = $u['id'];
			}
			$g = $obj->addGroup(_("All Users"),_("This group was created on install and is automatically assigned to new users. This can be disabled in User Manager Settings"),$allUsers);
			if(!$g['status']) {
				out(_("Unable to create default group"));
				return false;
			}
			$config = ["default-groups" => [$g['id']]];
			$gid = $g['id'];
			$this->updateDirectory($dirid, $dir['name'], 1, $config);
			//Default New Group Settings
			$this->setModuleSettingByGID($gid,'contactmanager','show', true);
			$this->setModuleSettingByGID($gid,'contactmanager','groups',[$gid]);
			$this->setModuleSettingByGID($gid,'fax','enabled', false);
			$this->setModuleSettingByGID($gid,'fax','attachformat',"pdf");
			$this->setModuleSettingByGID($gid,'faxpro','localstore',"true");
			//$this->setModuleSettingByGID($gid,'restapi','restapi_token_status', true);
			//$this->setModuleSettingByGID($gid,'restapi','restapi_users',array("self"));
			//$this->setModuleSettingByGID($gid,'restapi','restapi_modules',array("*"));
			//$this->setModuleSettingByGID($gid,'restapi','restapi_rate',"1000");
			$this->setModuleSettingByGID($gid,'xmpp','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Global','allowLogin',true);
			$this->setModuleSettingByGID($gid,'ucp|Global','originate', true);
			$this->setModuleSettingByGID($gid,'ucp|Settings','assigned', ["self"]);
			$this->setModuleSettingByGID($gid,'ucp|Cdr','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Cdr','assigned', ["self"]);
			$this->setModuleSettingByGID($gid,'ucp|Cdr','download', true);
			$this->setModuleSettingByGID($gid,'ucp|Cdr','playback', true);
			$this->setModuleSettingByGID($gid,'ucp|Cel','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Cel','assigned', ["self"]);
			$this->setModuleSettingByGID($gid,'ucp|Cel','download', true);
			$this->setModuleSettingByGID($gid,'ucp|Cel','playback', true);
			$this->setModuleSettingByGID($gid,'ucp|Presencestate','enabled',true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','assigned', ["self"]);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','download', true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','playback', true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','settings', true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','greetings', true);
			$this->setModuleSettingByGID($gid,'ucp|Voicemail','vmxlocater', true);
			$this->setModuleSettingByGID($gid,'ucp|Conferencespro','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Endpoint','enable', true);
			$this->setModuleSettingByGID($gid,'ucp|Endpoint','assigned', ["self"]);
			$this->setModuleSettingByGID($gid,'ucp|Conferencespro','assigned', ["linked"]);
			$this->setModuleSettingByGID($gid,'conferencespro','link', false);
			$this->setModuleSettingByGID($gid,'conferencespro','ivr', true);
			$this->setModuleSettingByGID($gid,'ucp|Sysadmin','vpn_enable', false);
			$tfsettings = ["login", "menuover", "conference_enable", "queue_enable", "timecondition_enable", "callflow_enable", "contact_enable", "voicemail_enable", "presence_enable", "parking_enable", "fmfm_enable", "dnd_enable", "cf_enable", "qa_enable", "lilo_enable"];
			foreach($tfsettings as $setting) {
				$this->setModuleSettingByGID($gid,'restapps',$setting, true);
			}
			$this->setModuleSettingByGID($gid,'restapps','conferences',['linked']);
			$asettings = ["queues", "timeconditions", "callflows", "contacts"];
			foreach($asettings as $setting) {
				$this->setModuleSettingByGID($gid,'restapps',$setting,['*']);
			}
			$this->setModuleSettingByGID($gid,"contactmanager","showingroups",["*"]);
			$this->setModuleSettingByGID($gid,'contactmanager','groups',["*"]);
			$this->setModuleSettingByGID($gid,'sysadmin','vpn_link', true);
			$this->setModuleSettingByGID($gid,'zulu','enable', true);
			$this->setModuleSettingByGID($gid,'zulu','enable_fax', true);
			$this->setModuleSettingByGID($gid,'zulu','enable_sms', true);
			$this->setModuleSettingByGID($gid,'zulu','enable_phone', true);
		}
	}

	/**
	 * Depreciated function to get the auth object
	 * @method getAuthObject
	 * @return object        The auth object
	 */
	public function getAuthObject() {
		$directory = $this->getDefaultDirectory();
		return $this->getDirectoryObjectByID($directory['id']);
	}

	/**
	 * Get all Direvtory Drivers
	 * @return array Array of valid directory engines
	 */
	private function getDirectoryDrivers() {
		$auths = [];
		foreach(glob(__DIR__."/functions.inc/auth/modules/*.php") as $auth) {
			$name = basename((string) $auth, ".php");
			if(!class_exists('FreePBX\modules\Userman\Auth\\'.$name)) {
				include(__DIR__."/functions.inc/auth/modules/".$name.".php");
			}
			$auths[] = $name;
		}
		return $auths;
	}

	public function getDirectoryObjectByID($id) {
		return $this->directories[$id] ?? null;
	}

	/**
	 * Delete directory by ID
	 * @method deleteDirectoryByID
	 * @param  int           $id The directory id
	 * @return boolean                  True if deleted
	 */
	public function deleteDirectoryByID($id) {
		$sql = "SELECT * FROM userman_users WHERE `auth` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
		$users = $sth->fetchAll(PDO::FETCH_ASSOC);
		foreach($users as $user){
			$this->deleteUserByID($user['id']);
		}

		$sql = "SELECT * FROM userman_groups WHERE `auth` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
		$groups = $sth->fetchAll(PDO::FETCH_ASSOC);
		foreach($groups as $group){
			$this->deleteGroupByGID($group['id']);
		}

		$sql = "DELETE FROM ".$this->directoryTable." WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);

		$this->setConfig("auth-settings",false,$id);
		$this->loadActiveDirectories();
		return true;
	}

	/**
	 * Get directory by id
	 * @method getDirectoryByID
	 * @param  int           $id The directory id
	 * @return mixed               Array if found, false if not
	 */
	public function getDirectoryByID($id) {
		$sql = "SELECT * FROM ".$this->directoryTable." WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$id]);
		$settings = $this->getConfig("auth-settings",$id);
		$settings = is_array($settings) ? $settings : [];
		$out = $sth->fetch(PDO::FETCH_ASSOC);
		if(empty($out)) {
			return false;
		}
		$out['config'] = $settings;
		return $out;
	}

	/**
	 * Add Directory
	 * @method addDirectory
	 * @param  string       $driver   The driver name
	 * @param  string       $name     The directory name
	 * @param  array          $settings Array of diretory settings
	 * @return integer                    The directory ID
	 */
	public function addDirectory($driver, $name, $enable, $settings=[]) {
		$sql = "INSERT INTO ".$this->directoryTable." (`name`,`driver`,`active`) VALUES (?,?,?)";
		$sth = $this->db->prepare($sql);
		$sth->execute([$name, ucfirst(strtolower($driver)), ($enable ? 1 : 0)]);
		$id = $this->db->lastInsertId();
		$this->setConfig("auth-settings",$settings,$id);
		$this->loadActiveDirectories();
		return $id;
	}

	/**
	 * Update Directory
	 * @method updateDirectory
	 * @param  integer          $id       The directory ID
	 * @param  string          $name     The directory name
	 * @param  array          $settings Array of diretory settings
	 * @return integer                    The directory ID
	 */
	public function updateDirectory($id, $name, $enable, $settings=[]) {
		$sql = "UPDATE ".$this->directoryTable." SET `name` = ?, `active` = ? WHERE `id` = ?";
		$sth = $this->db->prepare($sql);
		$sth->execute([$name, ($enable ? 1 : 0), $id]);
		$this->setConfig("auth-settings",$settings,$id);
		$this->loadActiveDirectories();
		return $id;
	}

	/**
	 * This is here so that the processhooks callback has the right function name to hook into
	 *
	 * Note: Should never be called externally, use the above function!!
	 *
	 * @param {int} $id the user id of the deleted user
	 */
	private function delUser($id,$data) {
		$request = freepbxGetSanitizedRequest();
		$display = !empty($request['display']) ? $request['display'] : "";
	}

	/**
	 * This is here so that the processhooks callback has the right function name to hook into
	 *
	 * Note: Should never be called externally, use the above function!!
	 *
	 * @param {int} $gid the group id of the deleted group
	 */
	private function delGroup($gid,$data) {
		$request = freepbxGetSanitizedRequest();
		$display = !empty($request['display']) ? $request['display'] : "";
	}

	public function setPrimaryGroup($uid,$gid=null) {

	}

	/**
	 * Add a user to User Manager
	 *
	 * This adds a new user to user manager
	 *
	 * @param int    $directory The directory ID
	 * @param string $username The username
	 * @param string $password The user Password
	 * @param string $default The default user extension, there is an integrity constraint here so there can't be duplicates
	 * @param string $description a short description of this account
	 * @param array $extraData A hash of extra data to provide about this account (work, email, telephone, etc)
	 * @param bool $encrypt Whether to encrypt the password or not. If this is false the system will still assume its hashed as sha1, so this is only useful if importing accounts with previous sha1 passwords
	 * @return array
	 */
	public function addUserByDirectory($directory, $username, $password, $default='none', $description=null, $extraData=[], $encrypt = true) {
		$status = [];
  if(empty($username)) {
			throw new Exception(_("Username can not be blank"));
		}
		if(empty($password)) {
			throw new Exception(_("Password can not be blank"));
		}
		set_time_limit(0);
		$dir = $this->getDirectoryByID($directory);
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not add user")];
		}
		$display = !empty($_REQUEST['display']) ? $_REQUEST['display'] : "";
		if(isset($this->directories[$directory])){
			$status = $this->directories[$directory]->addUser($username, $password, $default, $description, $extraData, $encrypt);
		}
		if(!$status['status']) {
			return $status;
		}

		if(!empty($status['id'])) {
			$this->syncDisplayNameToExtension($status['id'], $extraData, $default);
		}

		return $status;
	}

	/**
	 * Add a user to User Manager
	 *
	 * This adds a new user to user manager
	 *
	 * @param string $username The username
	 * @param string $password The user Password
	 * @param string $default The default user extension, there is an integrity constraint here so there can't be duplicates
	 * @param string $description a short description of this account
	 * @param array $extraData A hash of extra data to provide about this account (work, email, telephone, etc)
	 * @param bool $encrypt Whether to encrypt the password or not. If this is false the system will still assume its hashed as sha1, so this is only useful if importing accounts with previous sha1 passwords
	 * @return array
	 */
	public function addUser($username, $password, $default='none', $description=null, $extraData=[], $encrypt = true) {
		if(empty($username)) {
			throw new Exception(_("Username can not be blank"));
		}
		if(empty($password)) {
			throw new Exception(_("Password can not be blank"));
		}
		
		// validating password
		$pwd = $this->password_policies($password);
		if(!$pwd["status"]){
			$error_content = '<div class="alert alert-warning" role="alert">';
			$error_content .= "<li> Password did not match the password polices</li>";
			foreach($pwd["error"] as $item => $error){
				$error_content .= "<li> ".$item." - ".$error."</li>";
			}
			$error_content .= '</div>';
			return ["status" => false, "message" => $error_content];
		}			

		set_time_limit(0);
		$dir = $this->getDefaultDirectory();
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not add user")];
		}
		$display = !empty($_REQUEST['display']) ? $_REQUEST['display'] : "";
		$status = $this->directories[$dir['id']]->addUser($username, $password, $default, $description, $extraData, $encrypt);
		if(!$status['status']) {
			return $status;
		}

		if(!empty($status['id'])) {
			$this->syncDisplayNameToExtension($status['id'], $extraData, $default);
		}

		return $status;
	}
	/*
	* This method will return the widgetsetting of a particular module
	*( @param array $widget )
	* $userid interger ( userman userid)
	* return an array with widget settings
	*/
	private function getUserModulesSettingBasedOnTemplate($widget,$userid){
		$widget['id'] = (string)Uuid::uuid4();
		$moduleuc = ucfirst((string) $widget['rawname']);
		$u = $this->getUserByID($userid);
		$defaultextension = $u['default_extension'];
		//when Rssfeeds comes the module name will be home. We can just retrun the same widget
		if($moduleuc == 'Home'){
			return $widget;
		}
		if (!$this->FreePBX->Modules->checkStatus($widget['rawname'])){
				return false;
		}
		//call the module api to get the widgetlist
		if(method_exists($this->FreePBX->$moduleuc,'getWidgetListByModule')){
			$widget = $this->FreePBX->$moduleuc->getWidgetListByModule($defaultextension,$userid,$widget);
			if(!$widget){
				return false;
			}else {
				return $widget;
			}
		}else {
			return $widget;
		}
		return false;
	}
	
	/* Update users settings by the given template setting*/
	public function updateUserUcpByTemplate($userid,$templateid){
		//add the side bar dasboards and its widgets
		$sql = "SELECT a.val, a.type,a.key FROM userman_template_settings a WHERE a.tid = :tid AND `key`='dashboard-simple-layout' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':tid' => $templateid]);
		$results = $sth->fetch(PDO::FETCH_ASSOC);
		$this->removeUCPSideDashboardSettingByID($userid);
		if($results) {
			$dashbords = [];
			if(!empty($results['val'])) {
				$dashbords = json_decode((string) $results['val'],true, 512, JSON_THROW_ON_ERROR);
			}
			$newsidedash = [];
			foreach($dashbords as $dash){
				$id = (string)Uuid::uuid4();
				$name = $dash['name'];
				$allowedwidget = [];
				$updatedwidget = $this->getUserModulesSettingBasedOnTemplate($dash,$userid);
				if(!$updatedwidget){
					//this is not a valid widget for this user
					continue;
				}
				$newsidedash[] = $updatedwidget;
			}
			$sidedashboards = json_encode($newsidedash, JSON_THROW_ON_ERROR);
			//insert sidebar dasboard widgets
			$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
			$sth = $this->db->prepare($sql);
			$sth->execute([':uid' => $userid, ':key' => $results['key'], ':val' => $sidedashboards, ':type'=>$results['type']]);
		}
		// Adding the main dashboards
		$sql = "SELECT a.val, a.type,a.key FROM userman_template_settings a WHERE a.tid = :tid AND `key`='dashboards' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':tid' => $templateid]);
		$results = $sth->fetch(PDO::FETCH_ASSOC);
		$this->removeUCPDashboardSettingByID($userid);
		if($results) {
			//we have all new dashboards ids here
			$dashbords = json_decode((string) $results['val'],true, 512, JSON_THROW_ON_ERROR);
			$newdashbords = [];
			foreach($dashbords as $dash){
				$id = (string)Uuid::uuid4();
				$widskey = 'dashboard-layout-'.$id;
				$newdashbords[] = ['id'=>$id,'name'=>$dash['name']];
				$layoutkey = 'dashboard-layout-'.$dash['id'];
				$sql = "select * from userman_template_settings where tid=:tid AND `key`=:key ";
				$sth = $this->db->prepare($sql);
				$sth->execute([':tid' => $templateid, ':key'=>$layoutkey]);
				$wids = $sth->fetch(PDO::FETCH_ASSOC);
				// no results continue to next loop
				if(!is_array($wids)) {
					continue;
				}
				unset($thiswidget);
				$thiswidget = [];
				$widgets = json_decode((string) $wids['val']??'',true, 512, JSON_THROW_ON_ERROR);
				$widgets = is_array($widgets)?$widgets:[];
				unset($allowedwidget);
				$allowedwidget = [];
				foreach($widgets as $widget){
					$updatedwidget = $this->getUserModulesSettingBasedOnTemplate($widget,$userid);
					if(!$updatedwidget){
						//this is not a valid widget for this user
						continue;
					}
					$thiswidget[] = $updatedwidget;
				}
				$updatedwidgets = json_encode($thiswidget, JSON_THROW_ON_ERROR);
				$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
				$sth = $this->db->prepare($sql);
				$sth->execute([':uid' => $userid, ':key' => $widskey, ':val' => $updatedwidgets, ':type'=>$wids['type']]);
			}
			$dashboards = json_encode($newdashbords, JSON_THROW_ON_ERROR);
			//insert the dasbord
			$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
			$sth = $this->db->prepare($sql);
			$sth->execute([':uid' => $userid, ':key' => $results['key'], ':val' => $dashboards, ':type'=>$results['type']]);
			return ['status'=>true, 'message' => _('User UCP updated')];
		}else {
			return ['status'=>false, 'message' => _('No_Dashboards_created')];
		}
	}
	/*Remove the Side dashbord of a user */
	public function removeUCPSideDashboardSettingByID($userid){
		$sql = "Delete from userman_users_settings where uid=:uid AND `key`='dashboard-simple-layout' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $userid]);
	}

	/*Remove the Main dashbord of a user */
	public function removeUCPDashboardSettingByID($userid){
		//remove all dashbord and its layout dashboards
		$sql = "select * from userman_users_settings where uid=:uid AND `key`='dashboards' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $userid]);
		$results = $sth->fetch(PDO::FETCH_ASSOC);
		if($results) {
			$dashbords = json_decode((string) $results['val'],true, 512, JSON_THROW_ON_ERROR);
			if(is_array($dashbords)){
				foreach($dashbords as $dash){
					$id = $dash['id'];
					$layoutkey = 'dashboard-layout-'.$id;
					$sql = "DELETE from userman_users_settings where uid=:uid AND `key`=:key ";
					$sth = $this->db->prepare($sql);
					$sth->execute([':uid' => $userid, ':key'=>$layoutkey]);
				}
			}
			$sql = "Delete from userman_users_settings where uid=:uid AND `key`='dashboards' ";
			$sth = $this->db->prepare($sql);
			$sth->execute([':uid' => $userid]);
		}
	}
	/*Add will delete and add
	* This function will copy the uid UCP dashbord and widgets to  templatesettings
	*/
	public function addTemplateSettings($tempid,$uid,$username = '',$createtemp = 'import'){
		$sql = "UPDATE userman_ucp_templates SET `hasupdated`=1 Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $tempid]);
		if($createtemp =='import'){
			$sql = "SELECT a.val, a.type,a.key FROM ".$this->userSettingsTable."  a, ".$this->userTable." b WHERE b.id = a.uid AND b.id = :id AND a.module = 'ucp|Global'";
			$sth = $this->db->prepare($sql);
			$sth->execute([':id' => $uid]);
			$results = $sth->fetchAll(PDO::FETCH_ASSOC);
			if(is_array($results)) {
				$this->removeUcpTemplatesID($tempid);
				foreach($results as $result){
					$sql = "INSERT INTO userman_template_settings(`tid`,`module`,`key`,`val`,`type`) VALUES(:tid,'UCP',:key,:val,:type)";
					$sth = $this->db->prepare($sql);
					$sth->execute([':tid' => $tempid, ':key' => $result['key'], ':val' => $result['val'], ':type'=>$result['type']]);
				}
			}
			return ['status'=>true, 'message' => _('Template updated')];
		}else {
			if($createtemp != 'import'){
				$this->removeUcpTemplatesID($tempid);
				return ['status'=>true, 'message' => _('Template Created')];
			}
		}
		return ['status'=>false, 'message' => _('Template Not updated')];
	}
	private function gettemplateCSVData($id = ""){
		if(empty($id)){
			$sql = "SELECT a.id,a.templatename,a.description,b.key,b.val,b.type FROM userman_ucp_templates a,userman_template_settings b Where a.id =b.tid";
			$params = []; 
		}
		else{	
			$sql = "SELECT a.id,a.templatename,a.description,b.key,b.val,b.type FROM userman_ucp_templates a,userman_template_settings b Where a.id =b.tid AND id=:id";
			$params = [':id' => $id]; 
		}		
		$sth = $this->db->prepare($sql);
		$sth->execute($params);
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		return $result;
	}
	public function removeUcpTemplatesID($tid) {
		$sql = "DELETE FROM userman_template_settings WHERE  `tid` = :tid ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':tid' => $tid]);
		return true;
	}
	/**
	 * Move User to Directory
	 * This only works on directories which allow adding users
	 * @method moveUserToDirectory
	 * @param  integer              $uid         User ID
	 * @param  integer              $directoryid Directory ID
	 * @return boolean                           True if success
	 */
	public function moveUserToDirectory($uid, $directoryid) {
		$user = $this->getUserByID($uid);
		if(empty($user)) {
			throw new Exception("User does not exist");
		}
		$permissions = $this->getAuthAllPermissions($user['auth']);
		if(!$permissions['removeUser']) {
			throw new Exception("Cant remove users from this directory");
		}
		$permissions = $this->getAuthAllPermissions($directoryid);
		if(!$permissions['addUser']) {
			throw new Exception("Cant add users to this directory");
		}
		$sql = "UPDATE ".$this->userTable." SET auth = :directoryid WHERE id = :id";
		$sth = $this->db->prepare($sql);
		return $sth->execute([":directoryid" => $directoryid, ":id" => $uid]);
	}

	/**
	 * Add Group by Directory
	 * @method addGroupByDirectory
	 * @param  int              $directory   The Directory ID
	 * @param  string              $groupname   The group name
	 * @param  string              $description The group description
	 */
	public function addGroupByDirectory($directory, $groupname, $description=null, $users=[]) {
		if(empty($groupname)) {
			throw new Exception(_("Groupname can not be blank"));
		}
		set_time_limit(0);
		$dir = $this->getDirectoryByID($directory);
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not add group")];
		}
		$display = !empty($_REQUEST['display']) ? $_REQUEST['display'] : "";
		//remove faulty users from group
		$fusers = [];
		foreach($users as $u) {
			if(!empty($u)) {
				$fusers[] = $u;
			}
		}
		$status = $this->directories[$directory]->addGroup($groupname, $description, $fusers);
		if(!$status['status']) {
			return $status;
		}
		return $status;
	}

	/**
	 * Add Group
	 * @method addGroup
	 * @param  string   $groupname   The Group Name
	 * @param  string   $description The group description
	 */
	public function addGroup($groupname, $description=null, $users=[], $extraData=[]) {
		if(empty($groupname)) {
			throw new Exception(_("Groupname can not be blank"));
		}
		set_time_limit(0);
		$dir = $this->getDefaultDirectory();
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not add group")];
		}
		$display = !empty($_REQUEST['display']) ? $_REQUEST['display'] : "";
		//remove faulty users from group
		$fusers = [];
		foreach($users as $u) {
			if(!empty($u)) {
				$fusers[] = $u;
			}
		}

		$status = $this->directories[$dir['id']]->addGroup($groupname, $description, $fusers, $extraData);
		if(!$status['status']) {
			return $status;
		}
		return $status;
	}

	/**
	 * Update User Extra Data
	 *
	 * This updates Extra Data about the user
	 * (fname,lname,title,email,cell,work,home,department)
	 *
	 * @param int $id The User Manager User ID
	 * @param array $data A hash of data to update (see above)
	 */
	public function updateUserExtraData($id,$data=[]) {
		$user = $this->getUserByID($id);
		if(empty($user)) {
			return false;
		}
		$o = $this->updateUser($id, $user['username'], $user['username'], $user['default_extension'], $user['description'], $data);
		return $o['status'];
	}

	/**
	 * Update User Extra Data
	 *
	 * This updates Extra Data about the user
	 * (fname,lname,title,email,cell,work,home,department)
	 *
	 * @param int $id The User Manager User ID
	 * @param array $data A hash of data to update (see above)
	 */
	public function updateGroupExtraData($gid,$data=[]) {
		$id = null;
  $group = $this->getGroupByID($id);
		if(empty($group)) {
			return false;
		}
		$o = $this->updateGroup($gid, $group['groupname'], $group['groupname'], $group['groupname'], $group['users'],false,$data);
		return $o['status'];
	}

	/**
	 * Update a User in User Manager
	 *
	 * This Updates a User in User Manager
	 *
	 * @param int $uid The User ID
	 * @param string $username The username
	 * @param string $password The user Password
	 * @param string $default The default user extension, there is an integrity constraint here so there can't be duplicates
	 * @param string $description a short description of this account
	 * @param array $extraData A hash of extra data to provide about this account (work, email, telephone, etc)
	 * @param string $password The updated password, if null then password isn't updated
	 * @return array
	 */
	public function updateUser($uid, $prevUsername, $username, $default='none', $description=null, $extraData=[], $password=null, $nodisplay = false) {
		if(!is_numeric($uid)) {
			throw new Exception(_("UID was not numeric"));
		}
		if(empty($prevUsername)) {
			throw new Exception(_("Previous Username can not be blank"));
		}

		if($password != ""){
			$pwd = $this->password_policies($password);
			if(!$pwd["status"]){
				$error_content = '<div class="alert alert-warning" role="alert">';
				$error_content .= "<li> Password did not match the password polices</li>";
				foreach($pwd["error"] as $item => $error){
					$error_content .= "<li> ".$item." - ".$error."</li>";
				}
				$error_content .= '</div>';
				return ["status" => false, "message" => $error_content];
			}			
		}

		set_time_limit(0);
		/**
		 * Coming from an adaptor that doesnt support username changes
		 */
		if(empty($username)) {
			$username = $prevUsername;
		}
		$u = $this->getUserByID($uid);
		$dir = $this->getDirectoryByID($u['auth']);
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not update user")];
		}

      	$modules = FreePBX::Modules();
		if ($modules->checkStatus('pbxmfa')) {
			if (!is_null($password)) {
				$this->FreePBX->Pbxmfa->resetTrustedDevices($username, 'ucp');
			}
			$res = $this->FreePBX->Pbxmfa->checkFieldValidationForUserman($uid, $_POST);
			if (!$res['status']) {
				return $res;
			}
		}

		if ($modules->checkStatus('missedcall') && !empty($extraData) && empty($extraData["email"])) {
			$res = $this->FreePBX->Missedcall->checkFieldValidationForUserman($uid, $_POST);
			if (!$res['status']) {
				return $res;
			}
		}
      
		$status = $this->directories[$u['auth']]->updateUser($uid, $prevUsername, $username, $default, $description, $extraData, $password, $nodisplay);
		if(!$status['status']) {
			return $status;
		}

		$this->syncDisplayNameToExtension($uid, $extraData, $default);
		$id = $status['id'];
		return $status;
	}

	/**
	 * Core hook: sync extension display name to linked User Manager user.
	 *
	 * Only applies to users in the PBX internal directory. External directory
	 * users (such as LDAP) are not updated from extension display names.
	 *
	 * @param string $extension The extension number
	 * @param array  $settings  Extension settings from Core
	 * @param bool   $editmode  Whether Core is in edit mode
	 */
	public function syncDisplayNameFromExtension($extension, $settings = [], $editmode = false) {
		if(self::$displayNameSyncInProgress || !$this->isDisplayNameSyncEnabled() || $this->getDisplayNameSyncDirection() !== 'extension_to_userman') {
			return;
		}

		if(empty($extension) || !isset($settings['name'])) {
			return;
		}

		$user = $this->getUserByDefaultExtension($extension);
		if(empty($user['id'])) {
			return;
		}

		$name = freepbx_trim($settings['name']);
		if($name === '' || $name === $user['displayname']) {
			return;
		}

		if($this->isExternalDirectoryUser($user)) {
			return;
		}

		self::$displayNameSyncInProgress = true;
		try {
			$sql = "UPDATE " . $this->userTable . " SET displayname = :displayname WHERE id = :id";
			$sth = $this->db->prepare($sql);
			$sth->execute([':displayname' => $name, ':id' => $user['id']]);
		} finally {
			self::$displayNameSyncInProgress = false;
		}
	}

	/**
	 * Sync User Manager display name to the linked extension when enabled.
	 *
	 * @param int         $uid       The User Manager user ID
	 * @param array       $extraData Updated user fields
	 * @param string|null $default   The user's default extension
	 */
	private function syncDisplayNameToExtension($uid, $extraData = [], $default = null) {
		if(self::$displayNameSyncInProgress || !$this->isDisplayNameSyncEnabled() || $this->getDisplayNameSyncDirection() !== 'userman_to_extension') {
			return;
		}
		if(!array_key_exists('displayname', $extraData)) {
			return;
		}
		$user = $this->getUserByID($uid);
		if(empty($user)) {
			return;
		}
		$extension = ($default !== null && $default !== 'none') ? $default : ($user['default_extension'] ?? 'none');
		if(empty($extension) || $extension === 'none') {
			return;
		}
		$displayname = freepbx_trim($extraData['displayname'] ?? '');
		$coreUser = $this->FreePBX->Core->getUser($extension);
		if(empty($coreUser) || $displayname === ($coreUser['name'] ?? '')) {
			return;
		}
		self::$displayNameSyncInProgress = true;
		try {
			$this->updateUserName($extension, $displayname);
		} finally {
			self::$displayNameSyncInProgress = false;
		}
	}

	private function isDisplayNameSyncEnabled() {
		return !empty($this->FreePBX->Config->get('USERMAN_DISPLAYNAME_SYNC'));
	}

	private function getDisplayNameSyncDirection() {
		$direction = $this->FreePBX->Config->get('USERMAN_DISPLAYNAME_SYNC_DIRECTION');
		return !empty($direction) ? $direction : 'userman_to_extension';
	}

	/**
	 * Whether a directory is an external auth source (not the PBX internal directory).
	 *
	 * @param int $directoryId The directory ID
	 * @return bool
	 */
	private function isExternalDirectory($directoryId) {
		$directory = $this->getDirectoryByID($directoryId);
		if(empty($directory['driver'])) {
			return false;
		}
		return strtolower($directory['driver']) !== 'freepbx';
	}

	/**
	 * Whether a User Manager user belongs to an external directory.
	 *
	 * @param array|int $user User record or directory ID
	 * @return bool
	 */
	private function isExternalDirectoryUser($user) {
		$directoryId = is_array($user) ? ($user['auth'] ?? null) : $user;
		if(empty($directoryId)) {
			return false;
		}
		return $this->isExternalDirectory($directoryId);
	}

	/**
	 * Bulk sync display names between User Manager and linked extensions.
	 *
	 * Extension to User Manager sync skips users from external directories.
	 *
	 * @param string   $from      Sync source: userman or extension
	 * @param bool     $dryRun    Preview changes without modifying records
	 * @param int|null $directory Limit sync to users in this directory
	 * @return array{scanned:int,updated:int,skipped:int,errors:array}
	 */
	public function bulkSyncDisplayNames($from, $dryRun = false, $directory = null) {
		$from = strtolower(freepbx_trim($from));
		if(!in_array($from, ['userman', 'extension'], true)) {
			throw new Exception(_("Invalid --from value. Use userman or extension."));
		}

		$stats = ['scanned' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
		$users = ($directory !== null) ? $this->getAllUsers($directory) : $this->getAllUsers();
		if(!is_array($users)) {
			return $stats;
		}

		foreach($users as $user) {
			$stats['scanned']++;
			$userId = $user['id'] ?? '';
			$username = $user['username'] ?? '';
			try {
				if($from === 'extension' && $this->isExternalDirectoryUser($user)) {
					$stats['skipped']++;
					continue;
				}

				$extension = $user['default_extension'] ?? 'none';
				if(empty($extension) || $extension === 'none') {
					$stats['skipped']++;
					continue;
				}
				$coreUser = $this->FreePBX->Core->getUser($extension);
				if(empty($coreUser)) {
					$stats['skipped']++;
					continue;
				}

				$usermanName = freepbx_trim($user['displayname'] ?? '');
				$extensionName = freepbx_trim($coreUser['name'] ?? '');

				if($from === 'userman') {
					if($usermanName === $extensionName) {
						$stats['skipped']++;
						continue;
					}
					if(!$dryRun) {
						$this->updateUserName($extension, $usermanName);
					}
					$stats['updated']++;
				} else {
					if($extensionName === '') {
						$stats['skipped']++;
						continue;
					}
					if($extensionName === $usermanName) {
						$stats['skipped']++;
						continue;
					}
					if(!$dryRun) {
						$sql = "UPDATE ".$this->userTable." SET displayname = :displayname WHERE id = :id";
						$sth = $this->db->prepare($sql);
						$sth->execute([':displayname' => $extensionName, ':id' => $userId]);
					}
					$stats['updated']++;
				}
			} catch (Exception $e) {
				$stats['errors'][] = sprintf(_("User %s (id %s): %s"), $username, $userId, $e->getMessage());
			}
		}

		return $stats;
	}

	/**
	 * Sync display names after external directory synchronization for linked primary extensions.
	 *
	 * Only users with a primary extension are processed. When direction is
	 * userman_to_extension, LDAP and other external directory display names are
	 * pushed to extensions. Extension to User Manager does not apply to external
	 * directory users.
	 *
	 * @param int $directory The directory ID
	 * @return array{scanned:int,updated:int,skipped:int,errors:array}|null
	 */
	public function syncDisplayNamesAfterDirectorySync($directory) {
		if(!$this->isDisplayNameSyncEnabled()) {
			return null;
		}

		if($this->getDisplayNameSyncDirection() !== 'userman_to_extension') {
			return null;
		}

		if(!$this->isExternalDirectory($directory)) {
			return null;
		}

		return $this->bulkSyncDisplayNames('userman', false, $directory);
	}

	/**
	 * Preview display name differences between User Manager and linked extensions.
	 *
	 * @return array{scanned:int,differences:array,skipped:int,errors:array}
	 */
	public function previewDisplayNameDifferences() {
		$stats = ['scanned' => 0, 'differences' => [], 'skipped' => 0, 'errors' => []];
		$users = $this->getAllUsers();
		if(!is_array($users)) {
			return $stats;
		}

		foreach($users as $user) {
			$stats['scanned']++;
			$userId = $user['id'] ?? '';
			$username = $user['username'] ?? '';
			try {
				$extension = $user['default_extension'] ?? 'none';
				if(empty($extension) || $extension === 'none') {
					$stats['skipped']++;
					continue;
				}
				$coreUser = $this->FreePBX->Core->getUser($extension);
				if(empty($coreUser)) {
					$stats['skipped']++;
					continue;
				}

				$usermanName = freepbx_trim($user['displayname'] ?? '');
				$extensionName = freepbx_trim($coreUser['name'] ?? '');
				if($usermanName === $extensionName) {
					$stats['skipped']++;
					continue;
				}

				$stats['differences'][] = [
					'username' => $username,
					'extension' => $extension,
					'userman_displayname' => $usermanName !== '' ? $usermanName : _('(empty)'),
					'extension_displayname' => $extensionName !== '' ? $extensionName : _('(empty)'),
				];
			} catch (Exception $e) {
				$stats['errors'][] = sprintf(_("User %s (id %s): %s"), $username, $userId, $e->getMessage());
			}
		}

		return $stats;
	}

	/**
	 * Update UCP template by Group
	 * @param int $gid The Group ID
	 * This will be called when  addGroupHook or updateGroupHook is called
	 */
	public function updateUCPtemplatebyGroup($gid) {
		$g = $this->getGroupByGID($gid);
		$users = $g['users'];
		$setting = $this->getAllModuleSettingsByGID($gid,'ucp|template');
		if(isset($setting['assigntemplate']) && $setting['assigntemplate'] == '1') {
			$tempid = $setting['templateid'];
			foreach($users as $user){
				// check already generated or not by userid
				$sql = "select * from userman_users_settings where uid=:uid AND `key`='dashboards' ";
				$sth = $this->db->prepare($sql);
				$sth->execute(array(':uid' => $user));
				$results = $sth->fetch(PDO::FETCH_ASSOC);
				if(!$results) { dbug("updateUCPtemplatebyGroup - $user, $tempid");
					$st = $this->updateUserUcpByTemplate($user,$tempid);
				}
			}
		}
	}

	/**
	 * Update Group
	 * @param string $prevGroupname The group's previous name
	 * @param string $groupname     The Groupname
	 * @param string $description   The group description
	 * @param array  $users         Array of users in this Group
	 */
	public function updateGroup($gid, $prevGroupname, $groupname, $description=null, $users=[], $nodisplay = false, $extraData=[]) {
		if(!is_numeric($gid)) {
			throw new Exception(_("GID was not numeric"));
		}
		if(empty($prevGroupname)) {
			throw new Exception(_("Previous Groupname can not be blank"));
		}
		set_time_limit(0);

		/**
		 * Coming from an adaptor that doesnt support groupname changes
		 */
		if(empty($groupname)) {
			$groupname = $prevGroupname;
		}
		//remove faulty users from group
		$fusers = [];
		foreach($users as $u) {
			if(!empty($u)) {
				$fusers[] = $u;
			}
		}

		$g = $this->getGroupByGID($gid);
		$dir = $this->getDirectoryByID($g['auth']);
		if($dir['locked']) {
			return ["status" => false, "message" => _("Directory is locked. Can not update group")];
		}
		$status = $this->directories[$g['auth']]->updateGroup($gid, $prevGroupname, $groupname, $description, $fusers, $nodisplay, $extraData);
		if(!$status['status']) {
			return $status;
		}
		return $status;
	}

	/**
	 * Resolve the remote client IP from Advanced Settings.
	 * Defaults to REMOTE_ADDR. When USERMAN_REMOTE_IP_SOURCE is HTTP_X_FORWARDED_FOR,
	 * the first valid IP from that header is used, falling back to REMOTE_ADDR.
	 *
	 * @return string
	 */
	public function getRemoteClientIp() {
		$source = $this->FreePBX->Config->get('USERMAN_REMOTE_IP_SOURCE');
		if($source === 'HTTP_X_FORWARDED_FOR') {
			$forwarded = $this->getRequestHeaderValue('X-Forwarded-For');
			foreach(array_map('trim', explode(',', $forwarded)) as $ip) {
				if($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
					return $ip;
				}
			}
		}
		return $_SERVER['REMOTE_ADDR'] ?? '';
	}

	private function getRemoteAuthAttemptKey($ip, $username) {
		return hash('sha256', strtolower((string) $username)."\0".(string) $ip);
	}

	private function getRemoteAuthAttempts() {
		$attempts = $this->getConfig('remoteAuthAttempts');
		return is_array($attempts) ? $attempts : [];
	}

	public function getRemoteAuthApiKey() {
		$key = $this->getConfig('remoteAuthKey');
		if(!is_string($key) || strlen($key) < 32) {
			$key = bin2hex(random_bytes(32));
			$this->setConfig('remoteAuthKey', $key);
		}
		return $key;
	}

	public function getRemoteAuthCsrfToken() {
		return hash_hmac('sha256', self::REMOTE_AUTH_CSRF_PURPOSE, $this->getRemoteAuthApiKey());
	}

	private function getRequestHeaderValue($headerName) {
		if(function_exists('getallheaders')) {
			$headers = getallheaders();
			if(is_array($headers)) {
				foreach($headers as $name => $value) {
					if(strcasecmp((string) $name, $headerName) === 0) {
						return (string) $value;
					}
				}
			}
		}
		$serverKey = 'HTTP_'.strtoupper(str_replace('-', '_', $headerName));
		return isset($_SERVER[$serverKey]) ? (string) $_SERVER[$serverKey] : '';
	}

	private function isValidRemoteAuthRequest() {
		$providedKey = $this->getRequestHeaderValue('X-FreePBX-Userman-Auth-Key');
		$providedCsrf = $this->getRequestHeaderValue('X-CSRF-Token');
		$expectedKey = $this->getRemoteAuthApiKey();
		$expectedCsrf = $this->getRemoteAuthCsrfToken();
		if($providedKey === '' || $providedCsrf === '') {
			return false;
		}
		return hash_equals($expectedKey, $providedKey) && hash_equals($expectedCsrf, $providedCsrf);
	}

	public function applyRemoteAuthBackoff($attemptNumber) {
		$attemptNumber = max(1, (int) $attemptNumber);
		$delayMs = (int) min(self::REMOTE_AUTH_BACKOFF_MAX_MS, self::REMOTE_AUTH_BACKOFF_BASE_MS * (2 ** min($attemptNumber - 1, 4)));
		usleep($delayMs * 1000);
	}

	private function logRemoteAuthAttempt($username, $ip, $success, $reason = '') {
		if(!function_exists('freepbx_log_security')) {
			return;
		}
		$user = $username !== '' ? $username : 'unknown';
		if($success) {
			freepbx_log_security('Remote auth success for '.$user.' from '.$ip.' via userman auth AJAX');
			return;
		}
		$suffix = $reason !== '' ? ' ('.$reason.')' : '';
		freepbx_log_security('Remote auth failure for '.$user.' from '.$ip.' via userman auth AJAX'.$suffix);
	}

	public function isRemoteAuthRateLimited($ip, $username) {
		$attempts = $this->getRemoteAuthAttempts();
		$key = $this->getRemoteAuthAttemptKey($ip, $username);
		if(empty($attempts[$key]['locked_until'])) {
			return false;
		}
		if(time() < (int) $attempts[$key]['locked_until']) {
			return true;
		}
		unset($attempts[$key]);
		$this->setConfig('remoteAuthAttempts', $attempts);
		return false;
	}

	public function recordRemoteAuthFailure($ip, $username) {
		$attempts = $this->getRemoteAuthAttempts();
		$key = $this->getRemoteAuthAttemptKey($ip, $username);
		$now = time();
		$entry = $attempts[$key] ?? ['failures' => [], 'locked_until' => 0];
		$entry['failures'] = array_values(array_filter($entry['failures'] ?? [], fn($ts) => ($now - (int) $ts) < self::REMOTE_AUTH_WINDOW));
		$entry['failures'][] = $now;
		$count = count($entry['failures']);
		if($count >= self::REMOTE_AUTH_MAX_ATTEMPTS) {
			$entry['locked_until'] = $now + self::REMOTE_AUTH_LOCKOUT;
			$entry['failures'] = [];
		}
		$attempts[$key] = $entry;
		foreach($attempts as $k => $v) {
			$locked = !empty($v['locked_until']) && (int) $v['locked_until'] > $now;
			$recent = !empty($v['failures']);
			if(!$locked && !$recent) {
				unset($attempts[$k]);
			}
		}
		$this->setConfig('remoteAuthAttempts', $attempts);
		return $count;
	}

	public function clearRemoteAuthFailures($ip, $username) {
		$attempts = $this->getRemoteAuthAttempts();
		$key = $this->getRemoteAuthAttemptKey($ip, $username);
		if(isset($attempts[$key])) {
			unset($attempts[$key]);
			$this->setConfig('remoteAuthAttempts', $attempts);
		}
	}

	/**
	 * Check Credentials against username with a password
	 *
	 * @param  {string} $username The username
	 * @param  {string} $password The sha
	 * @param  {boolean} $alsoCheckDefaultExt Try to validate the password against the user's default_extension if the username failed
	 * @return void
	 */
	public function checkCredentials($username, $password, $alsoCheckDefaultExt = false) {
		$sql = "SELECT u.username, d.id as dirid from userman_users u, userman_directories d WHERE username = ? AND u.auth = d.id AND d.active = 1 ORDER BY d.order LIMIT 1";
		$sth = $this->db->prepare($sql);
		$sth->execute([$username]);
		$user = $sth->fetch(PDO::FETCH_ASSOC);
		if(empty($user)) {
			if($alsoCheckDefaultExt) {
				$sql = "SELECT u.username, d.id as dirid from userman_users u, userman_directories d WHERE default_extension = ? AND u.auth = d.id AND d.active = 1 ORDER BY d.order LIMIT 1";
				$sth = $this->db->prepare($sql);
				$sth->execute([$username]);
				$user = $sth->fetch(PDO::FETCH_ASSOC);
				if(empty($user)) {
					return false;
				}
				$username = $user['username'];
			} else {
				return false;
			}
		}
		return $this->directories[$user['dirid']]->checkCredentials($username, $password);
	}

	/**
	 * Get the assigned devices (Extensions or ﻿(device/user mode) Users) for this User
	 *
	 * This funciton is depreciated. it only returns data for default_extension
	 *
	 * @param int $id The ID of the user from User Manager
	 * @return array
	 */
	public function getAssignedDevices($id) {
		$user = $this->getUserbyID($id);
		return !empty($user['default_extension']) ? [$user['default_extension']] : [];
	}

	/**
	 * Set the assigned devices (Extensions or ﻿(device/user mode) Users) for this User
	 *
	 * This function is depreciated and will do nothing
	 *
	 * @param int $id The ID of the user from User Manager
	 * @param array $devices The devices to add to this user as an array
	 * @return array
	 */
	public function setAssignedDevices($id,$devices=[]) {
		return true;
	}

	/**
	 * Get Globally Defined Sub Settings
	 *
	 * Gets all Globally Defined Sub Settings
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @return mixed false if nothing, else array
	 */
	public function getAllGlobalSettingsByID($uid) {
		$sql = "SELECT a.val, a.type, a.key FROM ".$this->userSettingsTable." a, ".$this->userTable." b WHERE b.id = a.uid AND b.id = :id AND a.module = 'global'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $uid]);
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if($result) {
			$fout = [];
			foreach($result as $res) {
				$fout[$res['key']] = (isset($result['type']) && $result['type'] == 'json-arr' && $this->isJson($result['val'])) ? json_decode((string) $result['val'],true, 512, JSON_THROW_ON_ERROR) : $result;
			}
			return $fout;
		}
		return false;
	}

	/**
	 * Get Globally Defined Sub Settings
	 *
	 * Gets all Globally Defined Sub Settings
	 *
	 * @param int $gid The ID of the group from User Manager
	 * @return mixed false if nothing, else array
	 */
	public function getAllGlobalSettingsByGID($gid) {
		$sql = "SELECT a.val, a.type, a.key FROM ".$this->groupSettingsTable." a, ".$this->groupTable." b WHERE b.id = a.gid AND b.id = :id AND a.module = 'global'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $gid]);
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if($result) {
			$fout = [];
			foreach($result as $res) {
				$fout[$res['key']] = (isset($result['type']) && $result['type'] == 'json-arr' && $this->isJson($result['val'])) ? json_decode((string) $result['val'],true, 512, JSON_THROW_ON_ERROR) : $result;
			}
			return $fout;
		}
		return false;
	}

	/**
	 * Get a single setting from a User
	 *
	 * Gets a single Globally Defined Sub Setting
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $setting The keyword that references said setting
	 * @param bool $null If true return null if the setting doesn't exist, else return false
	 * @return mixed null if nothing, else mixed
	 */
	public function getGlobalSettingByID($uid,$setting,$null=false) {
		$sql = "SELECT a.val, a.type FROM ".$this->userSettingsTable." a, ".$this->userTable." b WHERE b.id = a.uid AND b.id = :id AND a.key = :setting AND a.module = 'global'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $uid, ':setting' => $setting]);
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		if($result) {
			return ($result['type'] == 'json-arr' && $this->isJson($result['val'])) ? json_decode((string) $result['val'],true, 512, JSON_THROW_ON_ERROR) : $result['val'];
		}
		return ($null) ? null : false;
	}

	/**
	 * Get a single setting from a Group
	 *
	 * Gets a single Globally Defined Sub Setting
	 *
	 * @param int $gid The ID of the group from User Manager
	 * @param string $setting The keyword that references said setting
	 * @param bool $null If true return null if the setting doesn't exist, else return false
	 * @return mixed null if nothing, else mixed
	 */
	public function getGlobalSettingByGID($gid,$setting,$null=false) {
		$sql = "SELECT a.val, a.type FROM ".$this->groupSettingsTable." a, ".$this->groupTable." b WHERE b.id = a.gid AND b.id = :id AND a.key = :setting AND a.module = 'global'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $gid, ':setting' => $setting]);
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		if($result) {
			return ($result['type'] == 'json-arr' && $this->isJson($result['val'])) ? json_decode((string) $result['val'],true, 512, JSON_THROW_ON_ERROR) : $result['val'];
		}
		return ($null) ? null : false;
	}

	/**
	 * Get Locale Specific User Setting from Group
	 * @method getLocaleSpecificSetting
	 * @param  integer                   $uid     The User ID
	 * @param  string                   $keyword The keyword to lookup
	 * @return string                            Result of lookup
	 */
	public function getLocaleSpecificGroupSettingByUID($uid, $keyword) {
		$user = $this->getUserByID($uid, false);
		if(empty($user)) {
			return null;
		}
		$allowed = ["language", "timezone", "dateformat", "timeformat", "datetimeformat"];
		if(!in_array($keyword,$allowed)) {
			throw new Exception($keyword . " is not a valid keyword");
		}
		if(empty($user[$keyword])) {
			$groups = $this->getGroupsByID($uid);
			foreach($groups as $group) {
				$g = $this->getGroupByGID($group);
				if(!empty($g[$keyword])) {
					return $g[$keyword];
				}
			}
		}
		return null;
	}

	/**
	 * Get Locale Specific User Setting
	 * @method getLocaleSpecificSetting
	 * @param  integer                   $uid     The User ID
	 * @param  string                   $keyword The keyword to lookup
	 * @return string                            Result of lookup
	 */
	public function getLocaleSpecificSettingByUID($uid, $keyword) {
		$data = $this->getLocaleSpecificGroupSettingByUID($uid, $keyword);
		if(is_null($data)) {
			$user = $this->getUserByID($uid, false);
			return !empty($user[$keyword]) ? $user[$keyword] : null;
		}
		return $data;
	}

	/**
	 * Get Locale Specific User Setting
	 * @method getLocaleSpecificSetting
	 * @param  integer                   $uid     The User ID
	 * @param  string                   $keyword The keyword to lookup
	 * @return string                            Result of lookup
	 */
	public function getLocaleSpecificSetting($uid, $keyword) {
		return $this->getLocaleSpecificSettingByUID($uid, $keyword);
	}

	/**
	 * Gets a single setting after determining groups
	 * by merging group settings into user settings
	 * where as user settings will override groups
	 *
	 * -A true value always overrides a false
	 * -Arrays are merged
	 * -Blank/Empty Values will always take the group that has a setting
	 *
	 * @param int $uid     The user ID to lookup
	 * @param string $setting The setting to get
	 */
	public function getCombinedGlobalSettingByID($id, $setting, $detailed = false) {
		$groupid = -1;
		$groupname = "user";
		$output = $this->getGlobalSettingByID($id,$setting,true);
		if(is_null($output)) {
			$groups = $this->getGroupsByID($id);
			foreach($groups as $group) {
				$gs = $this->getGlobalSettingByGID($group,$setting,true);
				if(!is_null($gs)) {
					//Find and replace the word "self" with this users extension
					if(is_array($gs) && in_array("self",$gs)) {
						$i = array_search ("self", $gs);
						$user = $this->getUserByID($id);
						if($user['default_extension'] !== "none") {
							$gs[$i] = $user['default_extension'];
						}
					}
					$output = $gs;
					$groupid = $group;
					break;
				}
			}
		}
		if($detailed) {
			$grp = ($groupid >= 0) ? $this->getGroupByGID($groupid) : ['groupname' => 'user'];
			return ["val" => $output, "group" => $groupid, "setting" => $setting, "groupname" => $grp['groupname']];
		} else {
			return $output;
		}
	}

	/**
	 * UCP boolean-style settings inherited from groups: if any group grants (true), the effective value is true.
	 * Previously only the first group with a stored value was used, so a deny in an earlier group hid a grant from another.
	 */
	private function isOrMergedGroupBooleanSetting($module, $setting) {
		if(strpos((string) $module, 'ucp|') !== 0) {
			return false;
		}
		if($module === 'ucp|Global' && in_array($setting, ['allowLogin', 'originate', 'tour'], true)) {
			return true;
		}
		return in_array($setting, ['enable', 'enabled', 'playback', 'download', 'settings', 'greetings', 'vmxlocater', 'vmxlocator', 'vpn_enable'], true);
	}

	private function moduleSettingBoolIsTrue($v) {
		if(is_bool($v)) {
			return $v;
		}
		if(is_int($v) || is_float($v)) {
			return ((int) $v) !== 0;
		}
		if(is_string($v)) {
			$l = strtolower($v);
			return $v === '1' || $l === 'true' || $l === 'yes' || $l === 'on';
		}
		return false;
	}

	/**
	 * @return array{val: mixed, groupid: int}
	 */
	private function mergeBooleanModuleSettingAcrossGroups($module, $setting, $groups, $cached) {
		$foundAny = false;
		$anyTrue = false;
		$groupid = -1;
		$firstExplicitGroup = -1;
		foreach($groups as $group) {
			$gs = $this->getModuleSettingByGID($group, $module, $setting, true, $cached);
			if($gs === null || $gs === '') {
				continue;
			}
			$foundAny = true;
			if($firstExplicitGroup < 0) {
				$firstExplicitGroup = $group;
			}
			if($this->moduleSettingBoolIsTrue($gs)) {
				$anyTrue = true;
				if($groupid < 0) {
					$groupid = $group;
				}
			}
		}
		if(!$foundAny) {
			return ['val' => null, 'groupid' => -1];
		}
		if($anyTrue) {
			return ['val' => 1, 'groupid' => $groupid];
		}
		return ['val' => 0, 'groupid' => $firstExplicitGroup];
	}

	public function getCombinedModuleSettingByID($id, $module, $setting, $detailed = false, $cached = true) {
		$groupid = -1;
		$groupname = "user";
		$output = $this->getModuleSettingByID($id,$module,$setting,true,$cached);
		$output = ($output == "null") ? null : $output;
		if(is_null($output)) {
			$groups = $this->getGroupsByID($id);
			if($this->isOrMergedGroupBooleanSetting($module, $setting)) {
				$merged = $this->mergeBooleanModuleSettingAcrossGroups($module, $setting, $groups, $cached);
				$output = $merged['val'];
				$groupid = $merged['groupid'];
			} else {
				foreach($groups as $group) {
					$gs = $this->getModuleSettingByGID($group,$module,$setting,true,$cached);
					if(!is_null($gs)) {
						//Find and replace the word "self" with this users extension
						if(is_array($gs) && in_array("self",$gs)) {
							$i = array_search ("self", $gs);
							$user = $this->getUserByID($id);
							if($user['default_extension'] !== "none") {
								$gs[$i] = $user['default_extension'];
							}
						}
						$output = $gs;
						$groupid = $group;
						break;
					}
				}
			}
		}else {
			// add the default extension also in the array if the setting is 'assigned'
			if($setting =='assigned'){
				$gsoutput = [];
				$groups = $this->getGroupsByID($id);
				foreach($groups as $group) {
					$gs = $this->getModuleSettingByGID($group,$module,$setting,true,$cached);
					if(!is_null($gs)) {
						//Find and replace the word "self" with this users extension
						if(is_array($gs) && in_array("self",$gs)) {
							$i = array_search ("self", $gs);
							$user = $this->getUserByID($id);
							if($user['default_extension'] !== "none") {
								$gs[$i] = $user['default_extension'];
							}
						}
						$gsoutput = is_array($gs) ? $gs : [$gs];
						break;
					}
				}
				$output = array_merge($output,$gsoutput);
			}
		}
		if($detailed) {
			$grp = ($groupid >= 0) ? $this->getGroupByGID($groupid) : ['groupname' => 'user'];
			return ["val" => $output, "null" => is_null($output), "group" => $groupid, "setting" => $setting, "module" => $module, "groupname" => $grp['groupname']];
		} else {
			return $output;
		}
	}

	/**
	 * Set Globally Defined Sub Setting
	 *
	 * Sets a Globally Defined Sub Setting
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $setting The keyword that references said setting
	 * @param mixed $value Can be an array, boolean or string or integer
	 * @return mixed false if nothing, else array
	 */
	public function setGlobalSettingByID($uid,$setting,mixed $value) {
		if(is_null($value)) {
			return $this->removeGlobalSettingByID($uid,$setting);
		}
		if(is_bool($value)) {
			$value = ($value) ? 1 : 0;
		}
		$type = is_array($value) ? 'json-arr' : null;
		$value = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
		$sql = "REPLACE INTO ".$this->userSettingsTable." (`uid`, `module`, `key`, `val`, `type`) VALUES(:uid, :module, :setting, :value, :type)";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $uid, ':module' => 'global', ':setting' => $setting, ':value' => $value, ':type' => $type]);
		return true;
	}

	/**
	 * Remove a Globally Defined Sub Setting
	 * @param int $uid     The user ID
	 * @param string $setting The setting Name
	 */
	public function removeGlobalSettingByID($uid,$setting) {
		$sql = "DELETE FROM ".$this->userSettingsTable." WHERE `module` = :module AND `uid` = :uid AND `key` = :setting";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $uid, ':module' => 'global', ':setting' => $setting]);
		return true;
	}

	/**
	 * Set Globally Defined Sub Setting
	 *
	 * Sets a Globally Defined Sub Setting
	 *
	 * @param int $gid The ID of the group from User Manager
	 * @param string $setting The keyword that references said setting
	 * @param mixed $value Can be an array, boolean or string or integer
	 * @return mixed false if nothing, else array
	 */
	public function setGlobalSettingByGID($gid,$setting,mixed $value) {
		if(is_null($value)) {
			return $this->removeGlobalSettingByGID($gid,$setting);
		}
		if(is_bool($value)) {
			$value = ($value) ? 1 : 0;
		}
		$type = is_array($value) ? 'json-arr' : null;
		$value = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
		$sql = "REPLACE INTO ".$this->groupSettingsTable." (`gid`, `module`, `key`, `val`, `type`) VALUES(:gid, :module, :setting, :value, :type)";
		$sth = $this->db->prepare($sql);
		$sth->execute([':gid' => $gid, ':module' => 'global', ':setting' => $setting, ':value' => $value, ':type' => $type]);
		return true;
	}

	/**
	 * Remove a Globally defined sub setting
	 * @param int $gid     The group ID
	 * @param string $setting The setting Name
	 */
	public function removeGlobalSettingByGID($gid,$setting) {
		$sql = "DELETE FROM ".$this->groupSettingsTable." WHERE `module` = :module AND `gid` = :gid AND `key` = :setting";
		$sth = $this->db->prepare($sql);
		$sth->execute([':gid' => $gid, ':module' => 'global', ':setting' => $setting]);
		return true;
	}

	/**
	 * Get All Defined Sub Settings by Module Name
	 *
	 * Get All Defined Sub Settings by Module Name
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $module The module rawname (this can be anything really, another reference ID)
	 * @return mixed false if nothing, else array
	 */
	public function getAllModuleSettingsByID($uid,$module) {
		$sql = "SELECT a.val, a.type, a.key FROM ".$this->userSettingsTable." a, ".$this->userTable." b WHERE b.id = :id AND b.id = a.uid AND a.module = :module";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $uid, ':module' => $module]);
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if($result) {
			$fout = [];
			foreach($result as $res) {
				$fout[$res['key']] = ($res['type'] == 'json-arr' && $this->isJson($res['val'])) ? json_decode((string) $res['val'],true, 512, JSON_THROW_ON_ERROR) : $res['val'];
			}
			return $fout;
		}
		return false;
	}

	/**
	 * Get All Defined Sub Settings by Module Name
	 *
	 * Get All Defined Sub Settings by Module Name
	 *
	 * @param int $gid The GID of the user from User Manager
	 * @param string $module The module rawname (this can be anything really, another reference ID)
	 * @return mixed false if nothing, else array
	 */
	public function getAllModuleSettingsByGID($gid,$module) {
		$sql = "SELECT a.val, a.type, a.key FROM ".$this->groupSettingsTable." a, ".$this->groupTable." b WHERE b.id = :id AND b.id = a.gid AND a.module = :module";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $gid, ':module' => $module]);
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if($result) {
			$fout = [];
			foreach($result as $res) {
				$fout[$res['key']] = ($res['type'] == 'json-arr' && $this->isJson($res['val'])) ? json_decode((string) $res['val'],true, 512, JSON_THROW_ON_ERROR) : $res['val'];
			}
			return $fout;
		}
		return false;
	}

	/**
	 * Get a single setting from a User by Module
	 *
	 * Gets a single Module Defined Sub Setting
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $module The module rawname (this can be anything really, another reference ID)
	 * @param string $setting The keyword that references said setting
	 * @param bool $null If true return null if the setting doesn't exist, else return false
	 * @return mixed false if nothing, else array
	 */
	public function getModuleSettingByID($uid,$module,$setting,$null=false,$cached=true) {
		$settings = $this->getAllModuleUserSettings($cached);

		return $settings[$uid][$module][$setting] ?? (($null) ? null : false);
	}

	/**
	 * Get all Module User Settings
	 * @return array The settings as an ASSOC array
	 */
	private function getAllModuleUserSettings($cached = true) {
		if($cached && !empty($this->moduleUserSettingsCache)) {
			return $this->moduleUserSettingsCache;
		}
		$sql = "SELECT * FROM ".$this->userSettingsTable;
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$results = $sth->fetchAll(PDO::FETCH_ASSOC);
		$final = [];
		foreach($results as $r) {
			$val = ($r['type'] == 'json-arr' && $this->isJson($r['val'])) ? json_decode((string) $r['val'],true, 512, JSON_THROW_ON_ERROR) : $r['val'];
			$final[$r['uid']][$r['module']][$r['key']] = $val;
		}
		$this->moduleUserSettingsCache = $final;
		return $this->moduleUserSettingsCache;
	}

	/**
	* Get a single setting from a User by Module
	*
	* Gets a single Module Defined Sub Setting
	*
	* @param int $uid The ID of the user from User Manager
	* @param string $module The module rawname (this can be anything really, another reference ID)
	* @param string $setting The keyword that references said setting
	* @param bool $null If true return null if the setting doesn't exist, else return false
	* @return mixed false if nothing, else array
	*/
	public function getModuleSettingByGID($gid,$module,$setting,$null=false,$cached=true) {
		$settings = $this->getAllModuleGroupSettings($cached);

		return $settings[$gid][$module][$setting] ?? (($null) ? null : false);
	}

	/**
	 * Get all Module Group Settings
	 * @return array The settings as an ASSOC array
	 */
	private function getAllModuleGroupSettings($cached=true) {
		if($cached && !empty($this->moduleGroupSettingsCache)) {
			return $this->moduleGroupSettingsCache;
		}
		$sql = "SELECT * FROM ".$this->groupSettingsTable;
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$results = $sth->fetchAll(PDO::FETCH_ASSOC);
		$final = [];
		foreach($results as $r) {
			$val = ($r['type'] == 'json-arr' && $this->isJson($r['val'])) ? json_decode((string) $r['val'],true, 512, JSON_THROW_ON_ERROR) : $r['val'];
			$final[$r['gid']][$r['module']][$r['key']] = $val;
		}
		$this->moduleGroupSettingsCache = $final;
		return $this->moduleGroupSettingsCache;
	}

	/**
	 * Set a Module Sub Setting
	 *
	 * Sets a Module Defined Sub Setting
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $module The module rawname (this can be anything really, another reference ID)
	 * @param string $setting The keyword that references said setting
	 * @param mixed $value Can be an array, boolean or string or integer
	 * @return mixed false if nothing, else array
	 */
	public function setModuleSettingByID($uid,$module,$setting,mixed $value,$emptyExistingCache = true) {
		if(is_null($value)) {
			$sql = "DELETE FROM ".$this->userSettingsTable." WHERE uid = :id AND module = :module AND `key` = :setting";
			$sth = $this->db->prepare($sql);
			$sth->execute([':id' => $uid, ':module' => $module, ':setting' => $setting]);
			if($emptyExistingCache){
				$this->moduleUserSettingsCache = [];
			}
			return true;
		}
		if(is_bool($value)) {
			$value = ($value) ? 1 : 0;
		}
		$type = is_array($value) ? 'json-arr' : null;
		$value = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
		$sql = "REPLACE INTO ".$this->userSettingsTable." (`uid`, `module`, `key`, `val`, `type`) VALUES(:id, :module, :setting, :value, :type)";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $uid, ':module' => $module, ':setting' => $setting, ':value' => $value, ':type' => $type]);
		if($emptyExistingCache){
			$this->moduleUserSettingsCache = [];
		}
		return true;
	}

	/**
	 * Set a Module Sub Setting
	 *
	 * Sets a Module Defined Sub Setting
	 *
	 * @param int $uid The ID of the user from User Manager
	 * @param string $module The module rawname (this can be anything really, another reference ID)
	 * @param string $setting The keyword that references said setting
	 * @param mixed $value Can be an array, boolean or string or integer
	 * @return mixed false if nothing, else array
	 */
	public function setModuleSettingByGID($gid,$module,$setting,mixed $value) {
		if(is_null($value)) {
			$sql = "DELETE FROM ".$this->groupSettingsTable." WHERE gid = :id AND module = :module AND `key` = :setting";
			$sth = $this->db->prepare($sql);
			$sth->execute([':id' => $gid, ':module' => $module, ':setting' => $setting]);
			$this->moduleGroupSettingsCache = [];
			return true;
		}
		if(is_bool($value)) {
			$value = ($value) ? 1 : 0;
		}
		$type = is_array($value) ? 'json-arr' : null;
		$value = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
		$sql = "REPLACE INTO ".$this->groupSettingsTable." (`gid`, `module`, `key`, `val`, `type`) VALUES(:id, :module, :setting, :value, :type)";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $gid, ':module' => $module, ':setting' => $setting, ':value' => $value, ':type' => $type]);
		$this->moduleGroupSettingsCache = [];
		return true;
	}

	/**
	 * Get all password reset tokens
	 */
	public function getPasswordResetTokens() {
		$tokens = $this->getGlobalsetting('passresettoken');
		$final = [];
		$time = time();
		if(!empty($tokens)) {
			foreach($tokens as $token => $data) {
				if(!empty($data['time']) &&  $data['valid'] < $time) {
					continue;
				}
				$final[$token] = $data;
			}
		}
		$this->setGlobalsetting('passresettoken',$final);
		return $final;
	}

	/**
	 * Reset all password tokens
	 */
	public function resetAllPasswordTokens() {
		$this->setGlobalsetting('passresettoken',[]);
	}

	/**
	 * Generate a password reset token for a user
	 * @param int $id The user ID
	 * @param string $valid How long the token key is valid for in string format eg: "5 minutes"
	 * @param bool $force Whether to forcefully generate a token even if one already exists
	 */
	public function generatePasswordResetToken($id, $valid = null, $force = false) {
		$user = $this->getUserByID($id);
		$time = time();
		$valid = !empty($valid) ? $valid : $this->tokenExpiration;
		if(!empty($user)) {
			$tokens = $this->getPasswordResetTokens();
			if(empty($tokens) || !is_array($tokens)) {
				$tokens = [];
			}
			foreach($tokens as $token => $data) {
				if(($data['id'] == $id) && !empty($data['time']) && $data['valid'] > $time) {
					if(!$force) {
						return false;
					}
				}
			}

			foreach ($tokens as $existing => $data) {
				if (isset($data['id']) && $data['id'] == $id) {
					unset($tokens[$existing]);
				}
			}
			$token = bin2hex(openssl_random_pseudo_bytes(16));
			$tokens[$token] = ["id" => $id, "time" => $time, "valid" => strtotime((string) $valid, $time)];
			$this->setGlobalsetting('passresettoken',$tokens);
			return ["token" => $token, "valid" => strtotime((string) $valid, $time)];
		}
		return false;
	}

	/**
	 * Validate Password Reset token
	 * @param string $token The token
	 */
	public function validatePasswordResetToken($token) {
		$tokens = $this->getPasswordResetTokens();
		if(empty($tokens) || !is_array($tokens)) {
			return false;
		}
		if(isset($tokens[$token])) {
			$user = $this->getUserByID($tokens[$token]['id']);
			if(!empty($user)) {
				return $user;
			}
		}
		return false;
	}

	/**
	 * Reset password for a user base on token
	 * then invalidates the token
	 * @param string $token       The token
	 * @param string $newpassword The password
	 */
	public function resetPasswordWithToken($token,$newpassword) {
		$user = $this->validatePasswordResetToken($token);
		if(!empty($user)) {
			$this->FreePBX->Hooks->processHooks($user);
			$tokens = $this->getGlobalsetting('passresettoken');
			foreach ($tokens as $existing => $data) {
				if (isset($data['id']) && $data['id'] == $user['id']) {
					unset($tokens[$existing]);
				}
			}
			$this->setGlobalsetting('passresettoken',$tokens);
			$this->updateUser($user['id'], $user['username'], $user['username'], $user['default_extension'], $user['description'], $user, $newpassword);
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Set a global User Manager Setting
	 * @param {[type]} $key   [description]
	 * @param {[type]} $value [description]
	 */
	public function setGlobalsetting($key, $value) {
		$settings = $this->getGlobalsettings();
		$settings[$key] = $value;
		$sql = "REPLACE INTO module_xml (`id`, `data`) VALUES('userman_data', ?)";
		$sth = $this->db->prepare($sql);
		return $sth->execute([json_encode($settings, JSON_THROW_ON_ERROR)]);
	}

	/**
	 * Get a global User Manager Setting
	 * @param {[type]} $key [description]
	 */
	public function getGlobalsetting($key) {
		$sql = "SELECT data FROM module_xml WHERE id = 'userman_data'";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		$results = !empty($result['data']) ? json_decode((string) $result['data'], true, 512, JSON_THROW_ON_ERROR) : [];
		return $results[$key] ?? null;
	}

	/**
	 * Get all global user manager settings
	 */
	public function getGlobalsettings() {
		$sql = "SELECT data FROM module_xml WHERE id = 'userman_data'";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		return !empty($result['data']) ? json_decode((string) $result['data'], true, 512, JSON_THROW_ON_ERROR) : [];
	}

	/**
	 * Pre 12 way to call hooks.
	 * @param string $action Action type
	 * @param mixed $data   Data to send
	 */
	private function callHooks($action,mixed $data=null) {
		$display = !empty($_REQUEST['display']) ? $_REQUEST['display'] : "";
		$ret = [];
		if(isset($this->registeredFunctions[$action])) {
			foreach($this->registeredFunctions[$action] as $function) {
				if(function_exists($function) && !empty($data['id'])) {
					$ret[$function] = $function($data['id'], $display, $data);
				}
			}
		}
		return $ret;
	}

	/**
	 * Migrate/Update Voicemail users to User Manager
	 * @param string $context The voicemail context to reference
	 */
	public function migrateVoicemailUsers($context = "default") {
		echo "Starting to migrate Voicemail users\\n";
		$config = $this->FreePBX->LoadConfig();
		$config->loadConfig("voicemail.conf");
		$context = empty($context) ? "default" : $context;
		if($context == "general" || empty($config->ProcessedConfig[$context])) {
			echo "Invalid Context: '".$context."'";
			return false;
		}

		foreach($config->ProcessedConfig[$context] as $exten => $vu) {
			$vars = explode(",",(string) $vu);
			$password = $vars[0];
			$displayname = $vars[1];
			$email = !empty($vars[2]) ? $vars[2] : '';
			$z = $this->getUserByDefaultExtension($exten);
			if(!empty($z)) {
				echo "Voicemail User '".$z['username']."' already has '".$exten."' as it's default extension.";
				if(empty($z['email']) && empty($z['displayname'])) {
					echo "Updating email and displayname from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['email' => $email, 'displayname' => $displayname]);
				} elseif(empty($z['displayname'])) {
					echo "Updating displayname from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['displayname' => $displayname]);
				} elseif(empty($z['email'])) {
					echo "Updating email from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['email' => $email]);
				} else {
					echo "\\n";
				}
				continue;
			}
			$z = $this->getUserByUsername($exten);
			if(!empty($z)) {
				echo "Voicemail User '".$z['username']."' already exists.";
				if(empty($z['email']) && empty($z['displayname'])) {
					echo "Updating email and displayname from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['email' => $email, 'displayname' => $displayname]);
				} elseif(empty($z['displayname'])) {
					echo "Updating displayname from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['displayname' => $displayname]);
				} elseif(empty($z['email'])) {
					echo "Updating email from Voicemail.\\n";
					$this->updateUser($z['id'], $z['username'], $z['username'], $z['default_extension'], $z['description'], ['email' => $email]);
				} else {
					echo "\\n";
				}
				continue;
			}
			$user = $this->addUser($exten, $password, $exten, _('Migrated user from voicemail'), ['email' => $email, 'displayname' => $displayname]);
			if(!empty($user['id'])) {
				echo "Added ".$exten." with password of ".$password."\\n";
				if(!empty($email)) {
					$this->sendWelcomeEmail($user['id'], $password);
				}
			} else {
				echo "Could not add ".$exten." because: ".$user['message']."\\n";
			}
		}
		echo "\\nNow run: amportal a ucp enableall\\nTo give all users access to UCP";
	}

	public function sendWelcomeEmailToAll() {
		$users = $this->getAllUsers();
		foreach($users as $user) {
			$this->sendWelcomeEmail($user['id']);
		}
	}

	/**
	 * Sends a welcome email
	 * @param {int} The user ID
	 * @param {string} $password =              null If you want to send the password set it here
	 */
	public function sendWelcomeEmail($id, $password =  null) {
		global $amp_conf;
		$request = freepbxGetSanitizedRequest();
		$user = $this->getUserByID($id);
		if(empty($user) || empty($user['email'])) {
			return false;
		}

		$hostname = $this->getGlobalsetting("hostname");
		if(empty($hostname)) {
			$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https" : "http";
			$user['host'] = $protocol.'://'.$_SERVER["SERVER_NAME"];
		} else {
			$user['host'] = $hostname;
		}
		$user['brand'] = $this->brand;

		$usettings = $this->getAuthAllPermissions($user['auth']);
		if(!empty($password)) {
			$user['password'] = $password;
		} elseif(!$usettings['changePassword']) {
			$user['password'] = _("Set by your administrator");
		} else {
			$user['password'] = _("Obfuscated. To reset use the reset link in this email");
		}

		$mods = $this->callHooks('welcome',['id' => $user['id'], 'brand' => $user['brand'], 'host' => $user['host']]);
		$user['services'] = '';
		foreach($mods as $mod) {
			$user['services'] .= $mod . "\n";
		}

		$request['display'] = !empty($request['display']) ? $request['display'] : "";
		$mods = $this->FreePBX->Hooks->processHooks($user['id'], $request['display'], ['id' => $user['id'], 'brand' => $user['brand'], 'host' => $user['host'], 'password' => !empty($password)]);
		foreach($mods as $mod => $items) {
			foreach($items as $item) {
				$user['services'] .= $item . "\n";
			}
		}

		$dbemail = $this->getGlobalsetting('emailbody');
		$template = !empty($dbemail) ? $dbemail : file_get_contents(__DIR__.'/views/emails/welcome_text.tpl');
		if(preg_match('/\${([\w|\d]*)}/',(string) $template)) {
			preg_match_all('/\${([\w|\d]*)}/',(string) $template,$matches);
			foreach($matches[1] as $match) {
				$replacement = !empty($user[$match]) ? $user[$match] : '';
				$template = str_replace('${'.$match.'}',$replacement,(string) $template);
			}
		} else {
			preg_match_all('/%([\w|\d]*)%/',(string) $template,$matches);
			foreach($matches[1] as $match) {
				$replacement = !empty($user[$match]) ? $user[$match] : '';
				$template = str_replace('%'.$match.'%',$replacement,(string) $template);
			}
		}
		$email_options = ['useragent' => $this->brand, 'protocol' => 'mail'];
		$email = new CI_Email();
		if(function_exists('fetchFromEmail')) {
			$from = fetchFromEmail(true);
		} else {
			$from = !empty($amp_conf['AMPUSERMANEMAILFROM']) ? $amp_conf['AMPUSERMANEMAILFROM'] : 'freepbx@freepbx.org';
		}

		$mailtype = $this->getGlobalsetting('mailtype');
		$mailtype = $mailtype === 'html' ? 'html' : 'text';

		$email->set_mailtype($mailtype);
		$email->from($from);
		$email->to($user['email']);
		$dbsubject = $this->getGlobalsetting('emailsubject');
		$subject = !empty($dbsubject) ? $dbsubject : _('Your %brand% Account');
		preg_match_all('/%([\w|\d]*)%/',(string) $subject,$matches);
		foreach($matches[1] as $match) {
			$replacement = !empty($user[$match]) ? $user[$match] : '';
			$subject = str_replace('%'.$match.'%',$replacement,(string) $subject);
		}

		$this->sendEmail($user['id'],$subject,$template);
	}

	/**
	 * Send an email to a user
	 * @param int $id           The user ID
	 * @param string $subject   The email subject
	 * @param string $body      The email body
	 * @param string $forceType Type of email text or html
	 */
	public function sendEmail($id,$subject,$body,$forceType = null) {
		$user = $this->getUserByID($id);
		if(empty($user) || empty($user['email'])) {
			return false;
		}
		$email_options = ['useragent' => $this->brand, 'protocol' => 'mail'];
		$email = new CI_Email();

		//TODO: Stop gap until sysadmin becomes a full class
		if(!function_exists('sysadmin_get_storage_email') && $this->FreePBX->Modules->checkStatus('sysadmin') && file_exists($this->FreePBX->Config()->get('AMPWEBROOT').'/admin/modules/sysadmin/functions.inc.php')) {
			include $this->FreePBX->Config()->get('AMPWEBROOT').'/admin/modules/sysadmin/functions.inc.php';
		}

		if (function_exists('fetchFromEmail')) {
			$from = fetchFromEmail();
		} else {
			$femail = $this->FreePBX->Config()->get('AMPUSERMANEMAILFROM');
			if(function_exists('sysadmin_get_storage_email')) {
				$emails = sysadmin_get_storage_email();
				if(!empty($emails['fromemail']) && filter_var($emails['fromemail'],FILTER_VALIDATE_EMAIL)) {
					$femail = $emails['fromemail'];
				}
			}

			$from = !empty($femail) ? $femail : get_current_user() . '@' . gethostname();
		}

		$mailtype = $forceType ?? $this->getGlobalsetting('mailtype');
		$mailtype = $mailtype === 'html' ? 'html' : 'text';

		$email->set_mailtype($mailtype);
		$email->from($from);
		$email->to($user['email']);

		$email->subject($subject);
		$email->message($body);
		$email->send();
		return true;
	}

	/**
	 * Check if a string is JSON
	 * @param string $string The string to check
	 */
	private function isJson($string) {
		json_decode($string);
		return (json_last_error() == JSON_ERROR_NONE);
	}

	/**
	 * Get all extensions that are in user as the "default extension"
	 */
	private function getAllInUseExtensions() {
		$sql = 'SELECT default_extension FROM '.$this->userTable;
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$devices = $sth->fetchAll(PDO::FETCH_ASSOC);
		$used = [];
		foreach($devices as $device) {
			if($device['default_extension'] == 'none') {
				continue;
			}
			$used[] = $device['default_extension'];
		}
		return $used;
	}

	public function bulkhandlerGetTypes() {
		$directory = $this->getDefaultDirectory();
		if(empty($directory)) {
			return [];
		}
		$final = [];
		if($this->getAuthPermission($directory['id'],'addUser')) {
			$final['usermanusers'] = ['name' => _('User Manager Users'), 'description' => _('User Manager Users')];
		}
		if($this->getAuthPermission($directory['id'],'addGroup')) {
			$final['usermangroups'] = ['name' => _('User Manager Groups'), 'description' => _('User Manager Groups')];
		}
		$final['ucptemplates'] = ['name' => _('UCP Templates'), 'description' => _('UCP Templates')];
		return $final;
	}

	/**
	 * Get headers for the bulk handler
	 * @param  string $type The type of bulk handler
	 * @return array       Array of headers
	 */
	public function bulkhandlerGetHeaders($type) {
		switch ($type) {
			case 'usermanusers':
				$headers = ['username' => ['required' => true, 'identifier' => _('Login Name'), 'description' => _('Login Name')], 'password' => ['required' => true, 'identifier' => _('Password'), 'description' => _('Password - plaintext')], 'default_extension' => ['required' => true, 'identifier' => _('Primary Extension'), 'description' => _('Primary Linked Extension')], 'description' => ['identifier' => _('Description'), 'description' => _('Description')], 'fname' => ['identifier' => _('First Name'), 'description' => _('First Name')], 'lname' => ['identifier' => _('Last Name'), 'description' => _('Last Name')], 'displayname' => ['identifier' => _('Display Name'), 'description' => _('Display Name')]];

				return $headers;
			case 'usermangroups':
				$headers = ['groupname' => ['required' => true, 'identifier' => _('Group Name'), 'description' => _('Group Name')], 'description' => ['identifier' => _('Description'), 'description' => _('Description')]];

				return $headers;
			case 'ucptemplates':
				$headers = ['templatename' => ['required' => true, 'identifier' => _('Template Name'), 'description' => _('Template Name')], 'description' => ['identifier' => _('Description'), 'description' => _('Description')], 'template_1_key' => ['required' => true, 'identifier' => _('Key'), 'description' => _('template_1_key')], 'template_1_val' => ['required' => true, 'identifier' => _('Value'), 'description' => _('template_1_val')], 'template_1_type' => ['identifier' => _('Type'), 'description' => _('template_1_type')]];
				
				return $headers;				
		}
	}

	/**
	 * Validate Bulk Handler
	 * @param  string $type    The type of bulk handling
	 * @param  array $rawData Raw data of array
	 * @return array          Full blown status
	 */
	public function bulkhandlerValidate($type, $rawData) {
		$ret = NULL;

		switch ($type) {
		case 'usermanusers':
		case 'usermangroups':
			if (true) {
				$ret = ['status' => true];
			} else {
				$ret = ['status' => false, 'message' => sprintf(_('%s records failed validation'), count($rawData))];
			}
			break;
		}

		return $ret;
	}

	/**
	 * Actually import the users
	 * @param  string $type    The type of import
	 * @param  array $rawData The raw data as an array
	 * @return array          Full blown status
	 */
	public function bulkhandlerImport($type, $rawData, $replaceExisting = false) {
		$ret = NULL;
		switch ($type) {
			case 'usermanusers':
				$directory = $this->getDefaultDirectory();
				if(empty($directory)) {
					return ["status" => false, "message" => _("Please set a default directory in User Manager")];
				}
				if($this->getAuthPermission($directory['id'], 'addUser')) {
					if(is_array($rawData)){
						foreach ($rawData as $data) {
							if (empty($data['username'])) {
								return ["status" => false, "message" => _("username is required.")];
							}
							if (empty($data['default_extension'])) {
								return ["status" => false, "message" => _("default_extension is required.")];
							}

							$username = $data['username'];
							$default_extension = $data['default_extension'];
							$description = !empty($data['description']) ? $data['description'] : null;

							$extraData = ['fname' => $data['fname'] ?? null, 'lname' => $data['lname'] ?? null, 'displayname' => $data['displayname'] ?? null, 'title' => $data['title'] ?? null, 'company' => $data['company'] ?? null, 'department' => $data['department'] ?? null, 'email' => $data['email'] ?? null, 'cell' => $data['cell'] ?? null, 'work' => $data['work'] ?? null, 'home' => $data['home'] ?? null, 'fax' => $data['fax'] ?? null];

							$existing = $this->getUserByUsername($username,$directory['id']);
							if(!$replaceExisting && $existing) {
								return ["status" => false, "message" => _("User already exists")];
							}
							if ($existing) {
								try {
									$status = $this->updateUser($existing['id'], $username, $username, $default_extension, $description, $extraData, !empty($data['password']) ? $data['password'] : null);
								} catch (Exception $e) {
									return ["status" => false, "message" => $e->getMessage()];
								}
								if (!$status['status']) {
									$ret = ['status' => false, 'message' => $status['message']];
									return $ret;
								}
							} else {
								if (empty($data['password']) && empty($data['encrypted_password'])) {
									return ["status" => false, "message" => _("password is required.")];
								}
								try {
									$status = $this->addUser($username, !empty($data['encrypted_password']) ? $data['encrypted_password'] : $data['password'], $default_extension, $description, $extraData, !empty($data['encrypted_password']) ? false : true);
								} catch (Exception $e) {
									return ["status" => false, "message" => $e->getMessage()];
								}
								if (!$status['status']) {
									$ret = ['status' => false, 'message' => $status['message']];
									return $ret;
								}
							}

							break;
						}

						needreload();
						$ret = ['status' => true];
					}else{
						$ret = ['status' => false, 'message' => _("Empty data array.")];
					}
				} else {
					$ret = ['status' => false, 'message' => _("This authentication driver does not allow importing")];
				}
			break;
			case 'usermangroups':
				$directory = $this->getDefaultDirectory();
				if(empty($directory)) {
					return ["status" => false, "message" => _("Please set a default directory in User Manager")];
				}
				if($this->getAuthPermission($directory['id'], 'addGroup')) {
					foreach ($rawData as $data) {
						if (empty($data['groupname'])) {
							return ["status" => false, "message" => _("groupname is required.")];
						}

						$groupname = $data['groupname'];
						$description = !empty($data['description']) ? $data['description'] : null;

						$users = [];
						if (!empty($data['users'])) {
							$usernames = explode(',', (string) $data['users']);
							foreach ($usernames as $username) {
								$user = $this->getUserByUsername($username,$directory['id']);
								if ($user) {
									$users[] = $user['id'];
								}
							}
						}

						$existing = $this->getGroupByUsername($groupname);
						if(!$replaceExisting && $existing) {
							return ["status" => false, "message" => _("Group already exists")];
						}
						if ($existing) {
							try {
								$status = $this->updateGroup($existing['id'], $groupname, $groupname, $description, $users);
							} catch (Exception $e) {
								return ["status" => false, "message" => $e->getMessage()];
							}
							if (!$status['status']) {
								$ret = ['status' => false, 'message' => $status['message']];
								return $ret;
							}
						} else {
							try {
								$status = $this->addGroup($groupname, $description, $users);
							} catch (Exception $e) {
								return ["status" => false, "message" => $e->getMessage()];
							}
							if (!$status['status']) {
								$ret = ['status' => false, 'message' => $status['message']];
								return $ret;
							}
						}
					}
				} else {
					$ret = ['status' => false, 'message' => _("This authentication driver does not allow importing")];
				}
			break;
			case 'ucptemplates':
					foreach ($rawData as $data) {
						if (empty($data['templatename'])) {
							return ["status" => false, "message" => _("templatename is required.")];
						}
								//checking if exists using template name
						$existing = $this->getUCPTemplateByName($data);
						if(!$replaceExisting && $existing) {
							return ["status" => false, "message" => _("Template already exists")];
						}
						$grep = preg_grep('/^\D+_\d+/', array_keys($data));
						if(!empty($grep) && is_array($grep)){
							foreach ($grep as $key) {
								if (preg_match('/^(.*)_(\d+)_(.*)$/', (string) $key, $matches)) {
									$extras[$matches[1]][$matches[2] - 1][$matches[3]] = $data[$key];
								} else if (preg_match('/^(.*)_(\d+)$/', (string) $key, $matches)) {
									$extras[$matches[1]][$matches[2] - 1] = $data[$key];
								}
							}
							if($existing){
								//removing the existing one from db
									$this->removeTemplateByName($existing['id']);
							}
							//inserting the template into DB
							$this->addUcpTemplateViaCSV($data, $extras);
						}
					}
								
				break;			
		}

		return $ret;
	}

	/**
	 * Bulk handler export
	 * @param  string $type The type of bulk handler
	 * @return array       Array of data to be exporting
	 */
	public function bulkhandlerExport($type) {
		$data = NULL;

		switch ($type) {
		case 'usermanusers':
			$users = $this->getAllUsers();
			foreach ($users as $user) {
				$data[$user['id']] = ['username' => $user['username'], 'description' => $user['description'], 'default_extension' => $user['default_extension'], 'password' => '', 'encrypted_password' => $user['password'], 'fname' => $user['fname'], 'lname' => $user['lname'], 'displayname' => $user['displayname'], 'title' => $user['title'], 'company' => $user['company'], 'department' => $user['department'], 'email' => $user['email'], 'cell' => $user['cell'], 'work' => $user['work'], 'home' => $user['home'], 'fax' => $user['fax']];
			}

			break;
		case 'usermangroups':
			$users = $this->getAllUsers();
			$groups = $this->getAllGroups();
			foreach ($groups as $group) {
				$gu = [];
				//FREEPBX-15351 Bulk Export User Manager Groups does not export correct info in "users" field
				foreach($users as $user){
					foreach ($group['users'] as $key => $val) {
						if ($user['id'] == $val) {
							$gu[] = $user['username'];
						}
					}
				}

				$data[$group['id']] = ['groupname' => $group['groupname'], 'description' => $group['description'], 'users' => implode(',', $gu)];
			}

			break;
		case 'ucptemplates':
			$ucptemp = $this->gettemplateCSVData();
			$data = [];
			$count = 1;
			foreach($ucptemp as $key => $value){
				if($value['key'] =='allowLogin'){
					continue;
				}
				if(array_key_exists($value['id'], $data)){
					$count += 1;
					$data[$value['id']] = array_merge($data[$value['id']],
											['template_'.$count.'_key' => $value['key'], 'template_'.$count.'_val' => $value['val'], 'template_'.$count.'_type' => $value['type']]);
				}
				else{
					$count=1;
					$data[$value['id']] = ['templatename' => $value['templatename'], 'description' => $value['description'], 'template_'.$count.'_key' => $value['key'], 'template_'.$count.'_val' => $value['val'], 'template_'.$count.'_type' => $value['type']];
				}
			}
			break;			
		}
		return $data;
	}
	public function setDatabase($pdo){
	$this->db = $pdo;
	$this->globalDirectory->db = $this->db;
	foreach ($this->directories as $dirid => $directory) {
		$this->directories[$dirid]->db = $this->db;
	}
	return $this;
	}
	
	public function resetDatabase(){
	$this->db = $this->FreePBX->Database;
	$this->globalDirectory->db = $this->db;
	foreach ($this->directories as $dirid => $directory) {
		$this->directories[$dirid]->db = $this->db;
	}
	return $this;
	}
	public function dumpData($pdo, $version){
		$data = [];
		if ($version == 14) { // 13 and 14 
			$data['userman_directories'] = $pdo->query('select * from userman_directories')->fetchAll(PDO::FETCH_ASSOC);
			$data['userman_groups'] = $pdo->query('select * from userman_groups')->fetchAll(PDO::FETCH_ASSOC);
			$data['userman_groups_settings'] = $pdo->query('select * from userman_groups_settings')->fetchAll(PDO::FETCH_ASSOC);
			$data['userman_users'] = $pdo->query('select * from userman_users')->fetchAll(PDO::FETCH_ASSOC);
			$data['userman_users_settings'] = $pdo->query('select * from userman_users_settings')->fetchAll(PDO::FETCH_ASSOC);
		}
		elseif($version == 12) { //  12 only
			$data['userman_users'] = $pdo->query('select * from freepbx_users')->fetchAll(PDO::FETCH_ASSOC);
			$data['userman_users_settings'] = $pdo->query('select * from freepbx_users_settings')->fetchAll(PDO::FETCH_ASSOC);
		}else {
			$data['userman_users'] = [];
			$data['userman_users_settings'] = [];
		}
			
		return $data;
	}
	public function removeTemplateByName($id){
		$delTemp = "DELETE FROM userman_ucp_templates WHERE id=:id";
		$sth = $this->db->prepare($delTemp);
		$sth->execute([':id' => $id]);
		$delSettings = "DELETE FROM userman_template_settings WHERE tid=:id";
		$sth = $this->db->prepare($delSettings);
		$sth->execute([':id' => $id]);
	}
	public function getUCPTemplateByName($addData){
		$search = "SELECT * from userman_ucp_templates Where templatename=:name";
		$sth = $this->db->prepare($search);
		$sth->execute([':name' => $addData['templatename']]);
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		return $result;
	}
	public function addUcpTemplateViaCSV($addData, $extras){		
		//inserting into userman_ucp_templates
		$sql = "INSERT INTO userman_ucp_templates(`templatename`,`description`,`importedfromuname`)VALUES(:name,:description,'importedfromcsv')";
		$sth = $this->db->prepare($sql);
		$sth->execute([':name' => $addData['templatename'], ':description' => $addData['description']]);
		$id = $this->db->lastInsertId();
		//inserting into userman_template_settings
		foreach ($extras as $key => $type) {
			foreach ($type as $value) {
				if(!empty($value['key']) || !empty($value['val']) || !empty($value['type'])){
					$sql = "INSERT INTO userman_template_settings(`tid`,`module`,`key`,`val`,`type`) VALUES(:tid,'UCP',:key,:val,:type)";
					$sth = $this->db->prepare($sql);
					$sth->execute([':tid' => $id, ':key' => $value['key'], ':val' => $value['val'], ':type'=>$value['type']]);
				}
			}								
		}
	}
	public function addUcpTemplate($addData){
		$sql = "INSERT INTO userman_ucp_templates(`templatename`,`description`,`importedfromuid`,`importedfromuname`,`defaultexten`)VALUES(:name,:description,:importedfromuid,:importedfromuname,:defaultexten)";
		$sth = $this->db->prepare($sql);
		$sth->execute([':name' => $addData['templatename'], ':description' => $addData['description'], ':importedfromuid' => $addData['importedfromuid'], ':importedfromuname' => $addData['importedfromuname'], ':defaultexten' => $addData['defaultexten']]);
		$id = $this->db->lastInsertId();
		return $id;
	}

	public function getTemplateById($id) {
		$sql = "SELECT * from userman_ucp_templates Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $id]);
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		return $result;
	}

	public function updateUcpTemplate($editData){
		$sql = "UPDATE userman_ucp_templates SET `templatename`=:name,`importedfromuid`=:importedfromuid,`importedfromuname`=:importedfromuname,`defaultexten`=:defaultexten,`description`=:description,`hasupdated`=1 Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute([':name' => $editData['templatename'], ':importedfromuid'=>$editData['importedfromuid'], ':importedfromuname'=>$editData['importedfromuname'], ':defaultexten'=>$editData['defaultexten'], ':description' => $editData['description'], ':id' => $editData['id']]);
		return true;
	}

	public function addCallActivityGroup($addData) {
		if (empty($addData['groupname']) || empty($addData['users'])) {
			return false;
		}

		$gid = $this->_addCallActivityGroup($addData);
		if ($gid && $this->_addCallActivityUsers($gid, $addData['users'])) {
			return true;
		}

		return false;
	}

	public function _addCallActivityGroup($addData) {
		if (empty($addData['groupname'])) {
			return false;
		}

		$sql = "INSERT INTO userman_call_activity_groups(`groupname`,`description`)VALUES(:name,:description)";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':name' => $addData['groupname'], ':description' => $addData['description'] ));
		return $this->db->lastInsertId();
	}

	public function _addCallActivityUsers($gid, $users) {
		if (empty($gid) || empty($users)) {
			return false;
		}
		$userIds = explode(',', $users);
		$sql     = "INSERT INTO userman_call_activity_users(`uid`, `act_grp_id`) VALUES ";
		$values  = array();
		foreach ($userIds as $userId) {
			$values[] = "(:uid{$userId}, :act_grp_id{$userId})";
		}
		$sql .= implode(',', $values);
		$sth = $this->db->prepare($sql);
		foreach ($userIds as $userId) {
			$sth->bindValue(":uid{$userId}", $userId);
			$sth->bindValue(":act_grp_id{$userId}", $gid);
		}
		$sth->execute();
		$id = $this->db->lastInsertId();
		return $id;
	}

	public function updateCallActivityGroup($editData) {
		if (empty($editData['groupname']) || empty($editData['users'])) {
			return false;
		}
		if ($this->_updateCallActivityGroup($editData)) {
			if ($this->_updateCallActivityUsers($editData['id'], $editData['users'])) {
				return true;
			}
		}
		return false;
	}

	public function _updateCallActivityGroup($editData) {
		if (empty($editData['groupname']) || empty($editData['id'])) {
			return false;
		}
		$sql = "UPDATE userman_call_activity_groups SET `groupname`=:name,`description`=:description Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':name' => $editData['groupname'], ':description' => $editData['description'], ':id' => $editData['id'] ));
		return true;
	}

	public function _updateCallActivityUsers($gid, $users) {
		if (empty($gid) || empty($users)) {
			return false;
		}
		$userIds = explode(',', $users);
		$sql     = "DELETE FROM userman_call_activity_users WHERE act_grp_id=:gid";
		$sth     = $this->db->prepare($sql);
		$sth->execute(array( ':gid' => $gid ));
		$sql    = "INSERT INTO userman_call_activity_users(`uid`, `act_grp_id`) VALUES ";
		$values = array();
		foreach ($userIds as $userId) {
			$values[] = "(:uid{$userId}, :act_grp_id{$userId})";
		}
		$sql .= implode(',', $values);
		$sth = $this->db->prepare($sql);
		foreach ($userIds as $userId) {
			$sth->bindValue(":uid{$userId}", $userId);
			$sth->bindValue(":act_grp_id{$userId}", $gid);
		}
		$sth->execute();
		$this->FreePBX->Hooks->processHooks($gid);
		return true;
	}

	public function getCallActivityGroupById($id) {
		if (empty($id)) {
			return false;
		}
		$result = $this->_getCallActivityGroupById($id);
		if (!empty($result)) {
			$result['users']      = $this->_getCallActivityUsersByGID($id);
			$result['usersarray'] = array_column($result['users'], 'uid');
			$result['userslist']  = implode(',', $result['usersarray']);
		}

		return $result;
	}

	public function _getCallActivityGroupById($id) {
		if (empty($id)) {
			return false;
		}
		$sql = "SELECT * from userman_call_activity_groups Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':id' => $id ));
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		return $result;
	}

	public function _getCallActivityUsersByGID($gid) {
		if (empty($gid)) {
			return false;
		}
		$sql = "SELECT * from userman_call_activity_users Where act_grp_id=:gid";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':gid' => $gid ));
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		return $result;
	}
	public function getAllCallActivityGroups() {
		$results = [];
		$sql     = "SELECT * from userman_call_activity_groups";
		$sth     = $this->db->prepare($sql);
		$sth->execute();
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if (empty($result)) {
			debug("RETURNING EMPTY RESULT");
			return [];
		}
		foreach ($result as $row) {
			$row['users']     = $this->_getCallActivityUsersByGID($row['id']);
			$row['userslist'] = implode(',', array_column($row['users'], 'uid'));
			$results[]        = $row;
		}
		return $results;
	}
	function deleteCallActivityGroupByID($id) {
		if (empty($id)) {
			return array( "status" => false, "type" => "danger", "message" => _("Group Does Not Exist") );
		}
		$sql = "DELETE from userman_call_activity_groups Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':id' => $id ));
		$sql = "DELETE from userman_call_activity_users Where act_grp_id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute(array( ':id' => $id ));
		$this->FreePBX->Hooks->processHooks($id);
		return array( "status" => true, "type" => "success", "message" => _("Group Successfully Deleted") );
	}
	public function getAllUcpTemplates() {
		$sql = "SELECT * from userman_ucp_templates";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$result = $sth->fetchAll(PDO::FETCH_ASSOC);
		if(empty($result)) {
			return [];
		}
		$results =[];
		$key  =$this->getUnlockKeyTemplateCreator();
		foreach($result as $row){
			$row['key'] = $key;
			$results[] = $row;
		}
		return $results;
	}

	public function deleteUcpTemplateByID($id) {
		if(empty($id)) {
			return ["status" => false, "type" => "danger", "message" => _("Template Does Not Exist")];
		}
		$sql = "DELETE from userman_ucp_templates Where id=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $id]);
		$sql = "DELETE from userman_template_settings Where tid=:id";
		$sth = $this->db->prepare($sql);
		$sth->execute([':id' => $id]);
		return ["status" => true, "type" => "success", "message" => _("Template Successfully Deleted")];
	}

	/* This will retrun the freepbx driver based active directory
	 * if nothing found it will return the default directory
	*/
	private function getFreepbxDriverDirectory(){
		$sql = "SELECT * FROM ".$this->directoryTable." WHERE `active`= 1 AND `driver`='Freepbx' Order by `default` DESC LIMIT 1";
		$sth = $this->db->prepare($sql);
		$sth->execute();
		$dir = $sth->fetch(PDO::FETCH_ASSOC);
		return !empty($dir['id']) ? $this->getDirectoryByID($dir['id']) :  $this->getDefaultDirectory();;
	}

	/* delete template creator user */
	public function deletetemplatecreator(){
		$uid = $this->getTemplateCreator();
		$unusedexten = $this->getUnUsedextension();
		$this->FreePBX->Core->delDevice($unusedexten);
		$this->FreePBX->Core->delUser($unusedexten);
		$status = $this->deleteUserByID($uid);
		$this->delConfig('unlockkey','templatecreator');
		return ['status'=>$status,'message'=> 'Deleted the Generic User and Device'];
	}

/*Generate a User for Template creation,view/edit */
	public function generateTemplateCreator(){
		$unusedexten = $this->getUnUsedextension();
		$directory = $this->getFreepbxDriverDirectory();
		$groupid = 1;
		$email = $this->getNotificationEmail();
		$password = bin2hex(random_bytes(24));
		$ret = $this->addUserByDirectory($directory['id'], $this->getUserNameTemplateCreator(), $password, $unusedexten, _('Autogenerated user For Template Creation'), ['email' => $email, 'displayname' => $this->displayNameTemplateCreator]);
		if($ret['status']) {
			$directory = $directory['id'];
			$uid = $ret['id'];
			$groups = $this->getAllGroups();
			foreach($groups as $group) {
				if($group['auth'] == $directory && !in_array($uid,$group['users'])) {
					$group['users'][] = $uid;
					$groupid = $group['id'];
					$this->updateGroup($group['id'],$group['groupname'], $group['groupname'], $group['description'], $group['users']);
					break;
				}
			}
			//set all option to yes
			$sql = "select * from userman_groups_settings WHERE `gid`=? AND `module` like 'ucp|%' ";
			$sth = $this->db->prepare($sql);
			$sth->execute([$groupid]);
			$result = $sth->fetchAll(PDO::FETCH_ASSOC);
			foreach($result as $row){
				if($row['key'] == 'assigned'){
					continue;// we dont want  any specific extensions assigned, just want only default exten
				}
				$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`)VALUES(?,?,?,?,?)";
				$sth = $this->db->prepare($sql);
				$val = $row['val'];
				if($row['val'] == '0'){$val = 1;}
				if($row['val'] == 'no'){ $val = 'yes';}
				if($row['val'] == 'disable' ){$val='enable';}
				//disable allowLogin for template creator
				if($row['key'] == 'allowLogin'){
					$val = 1;
				}
				$sth->execute([$uid, $row['module'], $row['key'], $val, $row['type']]);
			}
			return ['status'=>true,'uid'=>$uid,'message'=> sprintf(_("Created the Generic User '%s'. This user is listed in the users table."), $this->displayNameTemplateCreator)];
		}else {
			return ['status'=>false,'message'=>'Unable to create the Generic User'];
		}
	}

	/*Generate a User for Template creation,view/edit */
	public function getTemplateCreator(){
		$sql = "select id,default_extension from userman_users where username = :username";
		$sth = $this->db->prepare($sql);
		$sth->execute([':username' => $this->getUserNameTemplateCreator()]);
		$result = $sth->fetch(PDO::FETCH_ASSOC);
		return $result['id'] ?? false;
	}

	/* set the key in kvstore for the template creator*/
	public function getUnlockKeyTemplateCreator(){
		$uid = $this->getTemplateCreator();
		if($uid != false){
			if(!$key = $this->getConfig('unlockkey','templatecreator')){
				//we already generated
				$key = (string)Uuid::uuid4();
				$this->setConfig('unlockkey',$key,'templatecreator');
				$this->setConfig($key,$uid,'templatecreator');
			}
			return $key;
		}
		return false;
	}

	/**This will be called from ucp to login to ucp with key 
	 * 
	 * FREEI-3486: UCP login with the template unlock key.
	 * Accept only the stored secret, then return its user id.
	 */
	public function getUidFromUnlockkey($key){
		$stored = $this->getConfig('unlockkey','templatecreator');
		if (!is_string($key) || empty($stored) || !hash_equals((string)$stored, $key)) {
			return false;
		}
		$uid = $this->getConfig($key,'templatecreator');
		return ctype_digit((string)$uid) ? (int)$uid : false;
	}
	
	private function getNotificationEmail(){
		$email ='';
		$sql = "SELECT `val` FROM kvstore_FreePBX WHERE `key` = 'notification_emails'";
		$sth = $this->database->prepare($sql);
		$sth->execute();
		$result = $sth->fetch(PDO::FETCH_BOTH);
		if(isset($result['val'])){
			$email = $result['val'];
		}
		return $email;
	}
	/* get/create a virtual unused extension to associate with Template Creator*/
	private function getUnUsedextension($exten = ''){
		$data = [];
  //get the virtual extension for the templatecreator
		$sql = "SELECT extension,name FROM users WHERE name= :name";
		$sth = $this->database->prepare($sql);
		$sth->execute([':name' => $this->getUserNameTemplateCreator()]);
		$result = $sth->fetch(PDO::FETCH_BOTH);
		if(isset($result['extension'])){
			return $result['extension'];
		}
		$email = $this->getNotificationEmail();
		//We dont have the extension !! lets create a virtual extension
		if($exten == ''){
			$exten = 9_919_988;
		}
		$data['tech'] = 'virtual';
		$data['extension'] = $exten;
		$data['channel'] ='';
		$data['name'] = $this->getUserNameTemplateCreator();
		$data['outboundcid'] ='';
		$data['email'] = $email;
		$data['fmfm'] = 'yes';
		$data['um'] = 'no';
		$data['vm'] = 'yes';
		$data['vmpwd'] = $exten;
		try {
			$this->FreePBX->Core->processQuickCreate($data['tech'], $exten, $data);
		}catch(Exception) {
			$exten = $exten + 1;
			$exten = $this->getUnUsedextension($exten);
		}
		return $exten;
	}
	function searchForId($id, $array) {
		foreach ($array as $key => $val) {
		if ($val['uid'] === $id) {
           return $key;
       }
   }
   return null;
}

	/* this is for reseting the template from UCP panel by the USER*/
	public function resetUserTemplateFromUCP($userid){
		$assigntemplate = $this->getCombinedModuleSettingByID($userid,'ucp|template','assigntemplate');
		$templateid = $this->getCombinedModuleSettingByID($userid,'ucp|template','templateid');
		if($assigntemplate == '0'){
			//template not assigned to use
			return ['status'=>false, 'message' => _('Template Not assigned')];
		}
		if($templateid > 0){
			return $this->updateUserUcpByTemplate($userid,$templateid);
		} else {
			return ['status'=>false, 'message' => _('Template Not assigned')];
		}
	}

	/* rebuild given users template settings*/
	public function rebuildtemplate($users = [], $tempid = ""){
		$count = 0;
		foreach($users as $user){
			$assigntemplate = $this->getCombinedModuleSettingByID($user,'ucp|template','assigntemplate');
			$templateid = $this->getCombinedModuleSettingByID($user,'ucp|template','templateid');
			if($assigntemplate == '0'){
				continue;// template not assigned
			}
			if($templateid ==  $tempid){
				$re = $this->updateUserUcpByTemplate($user,$tempid);
				if($re['status']){
					$count ++;
				}
			} 
		}
		if($count > 0){
			return ['status'=>true, 'message' => sprintf(_('%s User(s)  dashboard widgets reconfigured'), $count)];
		}
		return ['status'=>false, 'message' => _('widgets not reconfigured')];
	}

	/*
	* Return all members associated with the template
	*/
	public function getallMemberOfTemplate($tempid){
		$members = [];
		$users = $this->getAllUsers();
		$count = 0;
		foreach($users as $user){
			$assigntemplate = $this->getCombinedModuleSettingByID($user['id'],'ucp|template','assigntemplate');
			$templateid = $this->getCombinedModuleSettingByID($user['id'],'ucp|template','templateid');
			if($assigntemplate == '0'){
				continue;// template not assigned
			}
			if($templateid ==  $tempid && $user['username'] != $this->getUserNameTemplateCreator()){
				$members[] = $user;
			}
		}
		if(count($members) > 0){
			return ['status'=>true,'members'=> $members];
		}
		return ['status'=>false, 'message' => _('Members Not found')];
	}

	/*
	* Merge the existing  settings and tempalte settings
	*/
	public function mergeTemplateWithExistingUserSettings($userids,$tempid){
		foreach($userids as $userid){
			$assigntemplate = $this->getCombinedModuleSettingByID($userid,'ucp|template','assigntemplate');
			$templateid = $this->getCombinedModuleSettingByID($userid,'ucp|template','templateid');
			if($assigntemplate == '0'){
				return ['status'=>false, 'message' => _('Template Not assigned')];
			}
			if($templateid ==  $tempid){// this user is already assigned with same template
				return $this->ucpWidgetsCompaireAndUpdate($userid,$tempid);
			} 
		}
		return ['status'=>false, 'message' => _('Members Not found')];
	}
	/*
	* Compare and update the widgets
	*/
	private function ucpWidgetsCompaireAndUpdate($uid,$templateid){
		$dasboards = null;
  //add the side bar dasboards and its widgets
		$sql = "SELECT a.val, a.type,a.key FROM userman_template_settings a WHERE a.tid = :tid AND `key`='dashboard-simple-layout' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':tid' => $templateid]);
		$results = $sth->fetch(PDO::FETCH_ASSOC);
		if($results) {
			$usersidebar =  $this->getUCPSideDashboardSettingByID($uid);
			$this->removeUCPSideDashboardSettingByID($uid);
			$usersidebarwidgets = [];
			if(!empty($usersidebar['val'])) {
				$usersidebarwidgets = json_decode((string) $usersidebar['val'],true, 512, JSON_THROW_ON_ERROR);
			}
			$usersidebarwidgets = is_array($usersidebarwidgets)?$usersidebarwidgets:[];
			$dashbords = [];
			if(!empty($results['val'])) {
				$dashbords = json_decode((string) $results['val'],true, 512, JSON_THROW_ON_ERROR);
			}
			$dasboards = is_array($dasboards)?$dasboards:[];
			$mergedSettings = $this->mergeUserSettings($usersidebarwidgets,$dashbords);
			$newsidedash = [];
			foreach($mergedSettings as $dash){
				$id = (string)Uuid::uuid4();
				$name = $dash['name'];
				$updatedwidget = $this->getUserModulesSettingBasedOnTemplate($dash,$uid);
				if(!$updatedwidget){
					//this is not a valid widget for this user
					continue;
				}
				$newsidedash[] = $updatedwidget;
			}
			$sidedashboards = json_encode($newsidedash, JSON_THROW_ON_ERROR);
			//insert sidebar dasboard widgets
			$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
			$sth = $this->db->prepare($sql);
			$sth->execute([':uid' => $uid, ':key' => $results['key'], ':val' => $sidedashboards, ':type'=>$results['type']]);
		}
		// Adding the main dashboards
		$sql = "SELECT a.val, a.type,a.key FROM userman_template_settings a WHERE a.tid = :tid AND `key`='dashboards' ";
		$sth = $this->db->prepare($sql);
		$sth->execute([':tid' => $templateid]);
		$results = $sth->fetch(PDO::FETCH_ASSOC);
		if($results) {
			$usermaindash =  $this->getUCPMainDashboardSettingByID($uid);
			$userdash = [];
			if(!empty($usermaindash['val'])) {
				$userdash = json_decode((string) $usermaindash['val'],true, 512, JSON_THROW_ON_ERROR);
			}
			$userdash = is_array($userdash)?$userdash:[];
			$tempdashbords = [];
			if(!empty($results['val'])) {
				$tempdashbords = json_decode((string) $results['val'],true, 512, JSON_THROW_ON_ERROR);
			}
			$tempdashbords = is_array($tempdashbords)?$tempdashbords:[];
			$mergedSettings = $this->mergeMainDashboards($userdash,$tempdashbords,$templateid,$uid);
			$this->removeUCPDashboardSettingByID($uid);
			$newdashbords = [];
			foreach($mergedSettings['dashwidgets'] as $k => $dash){
				$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
				$sth = $this->db->prepare($sql);
				$key = 'dashboard-layout-'.$k;
				$jsonval = json_encode($dash, JSON_THROW_ON_ERROR);
				$sth->execute([':uid' => $uid, ':key' => $key, ':val' => $jsonval, ':type'=>'NULL']);
			}
				//insert the dasbord
			$sql = "INSERT INTO userman_users_settings(`uid`,`module`,`key`,`val`,`type`) VALUES(:uid,'ucp|Global',:key,:val,:type)";
			$sth = $this->db->prepare($sql);
			$dasboards = json_encode($mergedSettings['dashboard'], JSON_THROW_ON_ERROR);
			$sth->execute([':uid' => $uid, ':key' => 'dashboards', ':val' =>$dasboards, ':type'=>'json-arr']);
			return ['status'=>true, 'message' => _('User UCP updated')];
		}else {
			return ['status'=>false, 'message' => _('No Dashboards created')];
		}
	}
	private function getUCPSideDashboardSettingByID($uid){
		$sql = "SELECT * FROM  userman_users_settings WHERE `uid`=:uid AND `module`='ucp|Global' AND `key`='dashboard-simple-layout'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $uid]);
		return $sth->fetch(PDO::FETCH_ASSOC);
	}
	private function getUCPMainDashboardSettingByID($uid){
		$sql = "SELECT * FROM  userman_users_settings WHERE `uid`=:uid AND `module`='ucp|Global' AND `key`='dashboards'";
		$sth = $this->db->prepare($sql);
		$sth->execute([':uid' => $uid]);
		return $sth->fetch(PDO::FETCH_ASSOC);
	}
	/* Merge the userssettings and templateSettings
	* Preferece is for users settings
	*/
	private function mergeUserSettings($userSettings,$templateSettings){
		$userSettings = is_array($userSettings)?$userSettings:[];
		foreach($templateSettings as $wid){
			$found = false;
			foreach($userSettings as $uwid){
				if($uwid['rawname'] == $wid['rawname']){
					$found = true;
				}
			}
			if(!$found){
				//lets add to the settings
				$userSettings[] = $wid;
			}
		}
		return $userSettings;
	}
	/* merge the main Dashbord settings*/
	private function mergeMainDashboards($userSettings=[],$templateSettings=[],$templateid="",$uid=""){
		$dashbords =[];
		$dashbordsettings = [];
		foreach($templateSettings as $dash){
			$found = false;
			foreach($userSettings as $udash){
				if($udash['name'] == $dash['name']){
					$found = true;
					$userdashbordid = $udash['id'];
				}
			}
			if(!$found){
				$id = (string)Uuid::uuid4();
				$dashbords[] = ['id'=>$id,'name'=>$dash['name']];
				$layoutkey = 'dashboard-layout-'.$dash['id'];
				$sql = "select * from userman_template_settings where tid=:tid AND `key`=:key ";
				$sth = $this->db->prepare($sql);
				$sth->execute([':tid' => $templateid, ':key'=>$layoutkey]);
				$wids = $sth->fetch(PDO::FETCH_ASSOC);
				unset($thiswidget);
				$thiswidget = [];
				$widgets = json_decode((string) $wids['val'],true, 512, JSON_THROW_ON_ERROR);
				$widgets = is_array($widgets)?$widgets:[];
				foreach($widgets as $widget){
					$updatedwidget = $this->getUserModulesSettingBasedOnTemplate($widget,$uid);
					if(!$updatedwidget){
						//this is not a valid widget for this user
						continue;
					}
					$thiswidget[] = $updatedwidget;
				}
				$dashbordsettings[$id] = $thiswidget;
			}else {// found the same dashboard
				$sql = "select * from userman_template_settings where tid=:tid AND `key`=:key ";
				$sth = $this->db->prepare($sql);
				$id = (string)Uuid::uuid4();
				$dashbords[] = ['id'=>$id,'name'=>$dash['name']];
				$layoutkey = 'dashboard-layout-'.$dash['id'];
				$sth->execute([':tid' => $templateid, ':key'=>$layoutkey]);
				$twids = $sth->fetch(PDO::FETCH_ASSOC);
				$templatewidgetstoconvert = json_decode((string) $twids['val'],true, 512, JSON_THROW_ON_ERROR);
				unset($templatewidgets);
				foreach($templatewidgetstoconvert as $widget){
					$updatedwidget = $this->getUserModulesSettingBasedOnTemplate($widget,$uid);
					if(!$updatedwidget){
						//this is not a valid widget for this user
						continue;
					}
					$templatewidgets[] = $updatedwidget;
				}
				//get the user dashbord settings
				$sql = "select * from userman_users_settings where uid=:uid AND `key`=:key ";
				$sth = $this->db->prepare($sql);
				$layoutkey = 'dashboard-layout-'.$userdashbordid;
				$sth->execute([':uid' => $uid, ':key'=>$layoutkey]);
				$uwids = $sth->fetch(PDO::FETCH_ASSOC);
				$userwidgets = json_decode((string) $uwids['val'],true, 512, JSON_THROW_ON_ERROR);
				$mergedWidgets = $this->mergeUserSettings($userwidgets,$templatewidgets);
				$dashbordsettings[$id] = $mergedWidgets;
			}
		}
		// we have merged based on templates ,Now Lets get the users widgets and 
		foreach($userSettings as $udash){
			$found = false;
			foreach($dashbords as $key => $val){
				if($udash['name'] == $val['name']){
					$found = true;
				}
			}
			if(!$found){
				$sql = "select * from userman_users_settings where uid=:uid AND `key`=:key ";
				$sth = $this->db->prepare($sql);
				$id = $udash['id'];
				$widskey = 'dashboard-layout-'.$id;
				$dashbords[] = ['id'=>$id,'name'=>$udash['name']];
				$sth->execute([':uid' => $uid, ':key'=>$widskey]);
				$twids = $sth->fetch(PDO::FETCH_ASSOC);
				$templatewidgets = json_decode((string) $twids['val'],true, 512, JSON_THROW_ON_ERROR);
				$dashbordsettings[$id]= $templatewidgets;
			}
		}
		return ['dashboard'=>$dashbords,'dashwidgets'=>$dashbordsettings];
	}

	public function pwdExpReminder()
	{
		static $pwdExpReminder = false;
		if (!is_object($pwdExpReminder)) {
			include_once __DIR__ . "/PasswordExpReminder.php";
			$pwdExpReminder = new PasswordExpReminder();
		}
		return $pwdExpReminder;
	}

	public function resetPasswordExpiry($user)
	{
		$this->pwdExpReminder()->resetPasswordExpiry($user);
	}

	public function pwdShowPage()
	{
		return $this->pwdExpReminder()->usermanShowPage();
	}

	public function pwdAddGroup($id, $display, $data)
	{
		$this->pwdExpReminder()->usermanAddGroup($id, $display, $data);
	}

	public function pwdUpdateGroup($id, $display, $data)
	{
		$this->pwdExpReminder()->usermanUpdateGroup($id, $display, $data);
	}

	public function pwdAddUser($id, $display, $data)
	{
		$this->pwdExpReminder()->usermanAddUser($id, $display, $data);
	}

	public function pwdUpdateUser($id, $display, $data)
	{
		$this->pwdExpReminder()->usermanUpdateUser($id, $display, $data);
	}

	public function pwdDeleteUser($id, $display, $data)
	{
		if (isset($data['username'])) {
			$this->pwdExpReminder()->deleteReminderSettingsForUser($data['username'], $id);
		}
	}

	public function updateUserAccountCodes($directory) {
		$users = $this->getAllUsers($directory);
		foreach ($users as $user) {
			if($user['default_extension'] && $user['email']) {
				$astman = $this->FreePBX->astman;
				if ($astman->connected()) {
					$accCode = explode("@", $user['email'])[0];
					$astman->database_put("AMPUSER",$user['default_extension']."/accountcode",$accCode);

					$sql = "UPDATE sip SET data = :accCode WHERE `keyword`= 'accountcode' AND `id` = :id";
					$sth = $this->database->prepare($sql);
					$sth->execute(array('accCode' => $accCode, 'id' => $user['default_extension']));
				}
			}
		}
	}

	/**
	 * Update the display name for a linked extension.
	 *
	 * Updates the users table and Asterisk cidname without using Core.
	 *
	 * @param string $extension The extension number
	 * @param string $name      The display name
	 * @return bool
	 */
	public function updateUserName($extension, $name) {
		if (freepbx_trim($extension) === '') {
			return false;
		}
		$name = preg_replace(['/</','/>/'], ['(',')'], freepbx_trim($name ?? ''));
		$sql = "UPDATE users SET name = ? WHERE extension = ?";
		$sth = $this->db->prepare($sql);
		try {
			$sth->execute([$name, $extension]);
		} catch (\Exception $e) {
			return false;
		}
		$astman = $this->FreePBX->astman;
		if ($astman->connected()) {
			$astman->database_put("AMPUSER", $extension."/cidname", $name);
		}
		return true;
	}
}
