<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class signal extends eqLogic {

	/*     * *************************Attributs****************************** */

	/*     * *********************Méthodes d'instance************************* */

	public static function deamon_info() {
		$return = array();
		$return['log'] = __CLASS__;
		$return['state'] = 'nok';
		$pid_file = jeedom::getTmpFolder(__CLASS__) . '/deamon.pid';
		if (file_exists($pid_file)) {
			if (@posix_getsid((int)trim(file_get_contents($pid_file)))) {
				$return['state'] = 'ok';
			} else {
				shell_exec(system::getCmdSudo() . 'rm -rf ' . $pid_file . ' 2>&1 > /dev/null');
			}
		}
      
		// la réception temps réel n'existe qu'en json-rpc : en mode normal (ARM 32 bits) le démon est inutile
		if (!self::isJsonRpcMode()) {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('Non nécessaire sur ARM 32 bits (pas de réception temps réel)', __FILE__);
			return $return;
		}
		if (!self::hasNumber()) {
			$return['launchable'] = 'nok';
			$return['launchable_message'] = __('Aucun numéro configuré', __FILE__);
			return $return;
		}
		$return['launchable'] = 'ok';
		return $return;
	}

	public static function deamon_start() {
		log::remove(__CLASS__ . '_update');
		self::deamon_stop();
		$deamon_info = self::deamon_info();
		if ($deamon_info['launchable'] != 'ok') {
			throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
		}

		$signal_path = realpath(dirname(__FILE__) . '/../../resources/demond');
		chdir($signal_path);
      	
		$docker = eqLogic::byLogicalId('1::signal', 'docker2');
		if (!is_object($docker)) {
			throw new Exception(__('Le container Signal n\'est pas installé, lancez l\'installation du service depuis la configuration du plugin', __FILE__));
		}
		$statusDocker = $docker->getCmd(null, 'state');
		if (!is_object($statusDocker) || $statusDocker->execCmd() != 'running') {
			$docker->create();
			sleep(5);
		}

		// le démon écoute tous les comptes déclarés dans l'API (/v1/accounts)
		$cmd = '/usr/bin/node ' . $signal_path . '/signald.js'; // pas besoin des droits root
		$cmd .= ' --loglevel ' . log::convertLogLevel(log::getLogLevel(__CLASS__));
		$cmd .= ' --signal_server 127.0.0.1:' . config::byKey('port', __CLASS__);
		$cmd .= ' --callback ' . network::getNetworkAccess('internal', 'proto:127.0.0.1:port:comp') . '/plugins/signal/core/php/jeeSignal.php';
		$cmd .= ' --apikey ' . jeedom::getApiKey(__CLASS__);
		$cmd .= ' --pid ' . jeedom::getTmpFolder(__CLASS__) . '/deamon.pid';
		log::add(__CLASS__, 'info', 'Lancement démon signal : ' . str_replace(jeedom::getApiKey(__CLASS__), '***', $cmd));
		exec($cmd . ' >> ' . log::getPathToLog('signal') . ' 2>&1 &');
      
		$i = 0;
		while ($i < 10) {
			$deamon_info = self::deamon_info();
			if ($deamon_info['state'] == 'ok') {
				break;
			}
			sleep(1);
			$i++;
		}
		if ($i >= 10) {
			log::add(__CLASS__, 'error', 'Impossible de lancer le démon signal, vérifiez le log', 'unableStartDeamon');
			return false;
		}
		message::removeAll(__CLASS__, 'unableStartDeamon');
		return true;
	}

	public static function deamon_stop() {
		$pid_file = jeedom::getTmpFolder(__CLASS__) . '/deamon.pid';
		if (file_exists($pid_file)) {
			$pid = intval(trim(file_get_contents($pid_file)));
			system::kill($pid);
		}
		system::kill('signald.js');
	}

    /*
    * Fonction exécutée automatiquement tous les jours par Jeedom */
    public static function cronDaily() {
		// Il faut impérativement une réception tous les 35 jours maximum sinon l'autorisation API expire.
		// En json-rpc, signal-cli reçoit en continu : la réception manuelle n'est nécessaire qu'en mode normal (ARM 32 bits)
		if (self::isJsonRpcMode()) {
			return;
		}
		foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
			if ($eqLogic->getConfiguration('type') != 'groups') {
				$eqLogic->normalReceive();
			}
		}
    }

	/*
	* Mode de l'API signal-cli-rest-api
	* json-rpc-native partout, sauf sur ARM 32 bits où le binaire natif n'existe pas : mode normal
	*/
	public static function getApiMode() {
		$mode = config::byKey('apiMode', __CLASS__, '');
		if ($mode == '') {
			$arch = trim(shell_exec('dpkg --print-architecture 2>/dev/null'));
			$mode = (in_array($arch, array('armhf', 'armel'))) ? 'normal' : 'json-rpc-native';
			config::save('apiMode', $mode, __CLASS__);
		}
		return $mode;
	}

	/*
	* Numéros enregistrés ou liés dans l'API (0.102 : [{number, aci}], versions antérieures : ["+33..."])
	*/
	public static function getLinkedNumbers() {
		try {
			$accounts = json_decode(self::callApi('GET', '/v1/accounts', null, 10), true);
		} catch (Exception $e) {
			log::add(__CLASS__, 'debug', '[ACCOUNTS] ' . $e->getMessage());
			return array();
		}
		if (!is_array($accounts)) {
			return array();
		}
		$numbers = array();
		foreach ($accounts as $account) {
			if (is_array($account)) {
				$account = isset($account['number']) ? $account['number'] : '';
			}
			if (is_string($account) && $account != '') {
				$numbers[] = $account;
			}
		}
		return $numbers;
	}

	/*
	* Au moins un numéro actif configuré (hors équipements de groupe) : condition pour que le démon serve à quelque chose
	*/
	public static function hasNumber() {
		foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
			if ($eqLogic->getConfiguration('type') != 'groups' && trim($eqLogic->getConfiguration('numero')) != '') {
				return true;
			}
		}
		return false;
	}

	/*
	* Le démon n'est utile qu'en json-rpc et avec au moins un numéro
	*/
	public static function isDeamonNeeded() {
		return (self::isJsonRpcMode() && self::hasNumber());
	}

	public static function isJsonRpcMode() {
		return (self::getApiMode() == 'json-rpc-native');
	}
    
	/*
	* Génère le docker-compose du container signal-cli-rest-api
	* Depuis la 0.102 (s6-overlay, rootless), le container est lancé directement avec l'uid/gid de jeedom (www-data)
	*/
	public static function getDockerCompose() {
		$pluginPath = realpath(__DIR__ . '/../../');
		$compose = file_get_contents($pluginPath . '/resources/docker-compose.yaml');
		$port = trim(config::byKey('port', __CLASS__));
		$replace = array(
			'#jeedom_path#' => $pluginPath,
			'#userid#' => self::getDockerUser()['uid'],
			'#groupid#' => self::getDockerUser()['gid'],
			// l'API n'a pas d'authentification : elle n'est publiée que sur l'interface locale de la box
			'#ports#' => '      - "127.0.0.1:' . (($port == '') ? 8099 : $port) . ':8080"' . "\n",
			'#mode#' => self::getApiMode()
		);
		return str_replace(array_keys($replace), array_values($replace), $compose);
	}

	/*
	* Utilisateur exécutant le container : celui du serveur web de jeedom (www-data) pour qu'il puisse lire les données
	*/
	public static function getDockerUser() {
		$user = posix_getpwnam('www-data');
		if ($user === false) {
			return array('uid' => posix_geteuid(), 'gid' => posix_getegid());
		}
		return array('uid' => $user['uid'], 'gid' => $user['gid']);
	}

	/*
	* Prépare le dossier de données monté dans le container
	* L'image ne corrige plus les droits au démarrage : le dossier doit appartenir à l'utilisateur de jeedom
	*/
	public static function prepareDockerData() {
		$dataPath = realpath(__DIR__ . '/../../') . '/data';
		$configDir = $dataPath . '/signal-cli-config';
		if (!file_exists($configDir)) {
			mkdir($configDir, 0775, true);
		}
		$user = self::getDockerUser();
		shell_exec(system::getCmdSudo() . 'chown -R ' . $user['uid'] . ':' . $user['gid'] . ' ' . escapeshellarg($configDir));
		// ancien entrypoint (images < 0.102), plus utilisé
		if (file_exists($dataPath . '/entrypoint.sh')) {
			shell_exec(system::getCmdSudo() . 'rm -f ' . escapeshellarg($dataPath . '/entrypoint.sh'));
		}
	}

	/*
	* Met à jour le compose du container existant et le recrée si nécessaire (mise à jour du plugin)
	*/
	public static function updateDockerContainer() {
		$docker = eqLogic::byLogicalId('1::signal', 'docker2');
		if (!is_object($docker)) {
			return;
		}
		if (!class_exists('docker2')) {
			include_file('core', 'docker2', 'class', 'docker2');
		}
		self::prepareDockerData();
		$compose = self::getDockerCompose();
		if ($docker->getConfiguration('create::compose') == $compose) {
			return;
		}
		log::add(__CLASS__, 'info', __('Mise à jour de la configuration du container Signal', __FILE__));
		$docker->setConfiguration('create::compose', $compose);
		$docker->save();
		try {
			$docker->rm();
			sleep(5);
		} catch (\Throwable $th) {
		}
		$docker->create();
	}

  public static function backupExclude() {
  	return ["data/signal-cli-config/attachments"];  
  }
  
	// Fonction exécutée automatiquement après la sauvegarde (création ou mise à jour) de l'équipement
	public function postSave() {
		$info = $this->getCmd(null, 'received');
		if (!is_object($info)) {
			$info = new signalCmd();
			$info->setName(__('Message reçu', __FILE__));
		}
		$info->setOrder(1);
		$info->setLogicalId('received');
		$info->setEqLogic_id($this->getId());
		$info->setType('info');
		$info->setSubType('string');
		$info->setIsVisible(1);
		$info->setIsHistorized(1);
		$info->setDisplay('forceReturnLineAfter', true);
		$info->setConfiguration("historyPurge", "-3 month");
		$info->save();
		
		$info = $this->getCmd(null, 'receivedRaw');
		if (!is_object($info)) {
			$info = new signalCmd();
			$info->setName(__('Message brut reçu', __FILE__));
		}
		$info->setOrder(2);
		$info->setLogicalId('receivedRaw');
		$info->setEqLogic_id($this->getId());
		$info->setType('info');
		$info->setSubType('string');
		$info->setIsVisible(0);
		$info->setIsHistorized(1);
		$info->setConfiguration("historyPurge", "-3 month");
		$info->save();
      	
		$info = $this->getCmd(null, 'sourceName');
		if (!is_object($info)) {
			$info = new signalCmd();
			$info->setName(__('Nom de l\'expéditeur', __FILE__));
		}
		$info->setOrder(3);
		$info->setLogicalId('sourceName');
		$info->setEqLogic_id($this->getId());
		$info->setType('info');
		$info->setSubType('string');
		$info->setIsVisible(1);
		$info->setIsHistorized(1);
		$info->setDisplay('forceReturnLineAfter', true);
		$info->setConfiguration("historyPurge", "-3 month");
		$info->save();
      	
		$info = $this->getCmd(null, 'sourceNumber');
		if (!is_object($info)) {
			$info = new signalCmd();
			$info->setName(__('Numéro de l\'expéditeur', __FILE__));
		}
		$info->setOrder(4);
		$info->setLogicalId('sourceNumber');
		$info->setEqLogic_id($this->getId());
		$info->setType('info');
		$info->setSubType('string');
		$info->setIsVisible(1);
		$info->setIsHistorized(1);
		$info->setDisplay('forceReturnLineAfter', true);
		$info->setConfiguration("historyPurge", "-3 month");
		$info->save();
      
		// envoi message
		$cmd = $this->getCmd(null, 'sendMessage');
		if (!is_object($cmd)) {
			$cmd = new signalCmd();
			$cmd->setName(__('Envoi message', __FILE__));
		}
		$cmd->setOrder(5);
		$cmd->setLogicalId('sendMessage');
		$cmd->setConfiguration('type', 'send');
		$cmd->setEqLogic_id($this->getId());
		$cmd->setType('action');
		$cmd->setTemplate('dashboard', 'tile'); //template pour le dashboard
		$cmd->setDisplay('title_disable', 1);
		$cmd->setDisplay('message_disable', 0);
		$cmd->setDisplay('message_placeholder', 'Message');
		$cmd->setSubType('message');
		$cmd->setIsVisible(1);
		$cmd->setDisplay('forceReturnLineBefore', true);
		$cmd->save();
		
		// envoi message avec fichier
		$cmd = $this->getCmd(null, 'sendFile');
		if (!is_object($cmd)) {
			$cmd = new signalCmd();
			$cmd->setName(__('Envoi de fichier', __FILE__));
		}
		$cmd->setOrder(6);
		$cmd->setLogicalId('sendFile');
		$cmd->setConfiguration('type', 'sendWithAttachements');
		$cmd->setEqLogic_id($this->getId());
		$cmd->setType('action');
		$cmd->setSubType('message');
		$cmd->setIsVisible(0);
		$cmd->setDisplay('forceReturnLineBefore', true);
		$cmd->save();
      
      	$this->syncContacts();
      
		if (!self::isJsonRpcMode() && $this->getConfiguration('type') != 'groups') {
			$this->normalReceive();
		}

		// premier numéro configuré : le démon devient nécessaire, on le démarre sans attendre la gestion automatique
		if ($this->getConfiguration('type') != 'groups' && self::isDeamonNeeded() && config::byKey('deamonAutoMode', __CLASS__, 1) == 1) {
			$deamon = self::deamon_info();
			if ($deamon['state'] != 'ok') {
				try {
					plugin::byId(__CLASS__)->deamon_start();
				} catch (Exception $e) {
					log::add(__CLASS__, 'warning', $e->getMessage());
				}
			}
		}
      
	}

	// Fonction exécutée automatiquement avant la suppression de l'équipement
	public function preRemove() {
      	$number = $this->getConfiguration('numero');
      	$plugin = plugin::byId('signal');
      	// la désinscription locale fonctionne aussi en json-rpc (démon multi-comptes)
      	if(!empty($number)) {
          self::removeLocalDevice();
          // Delete associated groups
          $type = $this->getConfiguration("type");
          if($type != 'groups') {
              $eqLogicsGroups = eqLogic::byTypeAndSearchConfiguration($plugin->getId(), ["associatedNumber" => $number]);
              if(count($eqLogicsGroups) > 0) {
                foreach($eqLogicsGroups as $eqLogicGroups) {
                  	  log::add('signal', 'info', 'Suppression du groupe associé : ' . $eqLogicGroups->getName());
                      $eqLogicGroups->remove();
                }
              }
          }
        }
	}

	// Fonction exécutée automatiquement après la suppression de l'équipement
	public function postRemove() {
		// plus aucun numéro : le démon n'a plus rien à écouter
		if (count(eqLogic::byType(__CLASS__)) == 0) {
			self::deamon_stop();
		}
	}

	/*
	* Appel de l'API signal-cli-rest-api (container docker, accessible uniquement en local)
	* Les données sont encodées en JSON par PHP : aucune donnée ne transite par le shell
	* Retourne le corps brut de la réponse, lève une exception en cas d'erreur
	*/
	public static function callApi($_method, $_path, $_data = null, $_timeout = 30) {
		$port = trim(config::byKey('port', __CLASS__));
		$url = 'http://127.0.0.1:' . (($port == '') ? 8099 : $port) . $_path;
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $_method);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, $_timeout);
		if ($_data !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
		}
		$body = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);
		if ($body === false) {
			throw new Exception(__('Impossible de joindre l\'API Signal', __FILE__) . ' (' . $_method . ' ' . $_path . ') : ' . $curlError);
		}
		if ($httpCode >= 400) {
			$json = json_decode($body, true);
			$error = (is_array($json) && isset($json['error'])) ? $json['error'] : $body;
			throw new Exception(__('Erreur de l\'API Signal', __FILE__) . ' (' . $_method . ' ' . $_path . ', HTTP ' . $httpCode . ') : ' . $error);
		}
		return $body;
	}

	/*
	* Traitement d'un message reçu (websocket du démon ou réception manuelle en mode normal)
	*/
	public static function processReceived($_received) {
		if (!is_object($_received) || !isset($_received->envelope)) {
			return;
		}
		$envelope = $_received->envelope;
		if (isset($_received->exception) && is_object($_received->exception)) {
			return;
		}
		// suivant si on envoie à nous-même ou non, ce n'est pas la même clé dans le json
		$msg = '';
		if (!empty($envelope->dataMessage->message)) {
			$msg = $envelope->dataMessage->message;
		} elseif (!empty($envelope->syncMessage->sentMessage->message)) {
			$msg = $envelope->syncMessage->sentMessage->message;
		}
		$isGroupMessage = (!empty($envelope->syncMessage->sentMessage->groupInfo) || !empty($envelope->dataMessage->groupInfo));
		if ($msg == '' || $isGroupMessage) {
			return;
		}
		// sourceNumber est null quand l'expéditeur masque son numéro (confidentialité du numéro de téléphone Signal) :
		// il reste alors vide, l'UUID n'est conservé que dans le message brut
		$sender = !empty($envelope->sourceNumber) ? $envelope->sourceNumber : '';
		$sourceUuid = !empty($envelope->sourceUuid) ? $envelope->sourceUuid : '';
		$senderName = !empty($envelope->sourceName) ? $envelope->sourceName : '';
		$timestamp = isset($envelope->timestamp) ? $envelope->timestamp : '';
		$recipientNumber = isset($_received->account) ? $_received->account : '';

		foreach (eqLogic::byType(__CLASS__) as $eqLogic) {
			if ($eqLogic->getConfiguration('numero') != $recipientNumber) {
				continue;
			}
			log::add(__CLASS__, 'debug', '[RECEIVE] Message entrant, numéro ' . $recipientNumber . ', expéditeur ' . (($sender != '') ? $sender : $sourceUuid) . ' : ' . nl2br(htmlspecialchars($msg)));
			// nom inconnu de signal-cli : on reprend celui saisi dans la liste des contacts de l'équipement
			if ($senderName == '' && $sender != '' && is_array($eqLogic->getConfiguration('contactsList'))) {
				foreach ($eqLogic->getConfiguration('contactsList') as $contact) {
					if (isset($contact['number']) && $contact['number'] == $sender && !empty($contact['name'])) {
						$senderName = $contact['name'];
						break;
					}
				}
			}
			// valeurs fournies par l'expéditeur : échappées (affichées dans les widgets) et limitées à la taille de l'historique
			$sourceNumber = self::fitHistory($sender);
			$sourceName = self::fitHistory($senderName);
			$cmd = $eqLogic->getCmd(null, 'received');
			$cmdRaw = $eqLogic->getCmd(null, 'receivedRaw');
			$cmdSourceName = $eqLogic->getCmd(null, 'sourceName');
			$cmdSourceNumber = $eqLogic->getCmd(null, 'sourceNumber');
			if (!is_object($cmd) || !is_object($cmdRaw) || !is_object($cmdSourceName) || !is_object($cmdSourceNumber)) {
				break;
			}
			$msg = self::fitHistory(preg_replace("/\\r\\n/u", "\n", $msg));
			if ($cmd->execCmd() == $msg) { // on force un event intermédiaire pour prise en compte d'un message identique
				$cmd->event(' ', null);
				$cmdRaw->event(' ', null);
				$cmdSourceName->event(' ', null);
				$cmdSourceNumber->event(' ', null);
			}
			$cmd->event($msg, null);
			$cmdSourceNumber->event($sourceNumber, null);
			// toujours mis à jour, sinon le nom du précédent expéditeur resterait affiché
			$cmdSourceName->event($sourceName, null);
			$cmdRaw->event(self::buildRaw($sourceNumber, $sourceUuid, $sourceName, $timestamp), null);
			break;
		}
	}

	/*
	* Valeur échappée pour l'affichage, tronquée pour tenir dans l'historique jeedom (colonne value en varchar(127))
	* La troncature se fait avant l'échappement pour ne jamais couper une entité HTML
	*/
	private static function fitHistory($_text, $_max = 127) {
		$text = (string) $_text;
		$escaped = htmlspecialchars($text, ENT_QUOTES);
		if (mb_strlen($escaped) <= $_max) {
			return $escaped;
		}
		$length = min(mb_strlen($text), $_max - 3);
		do {
			$escaped = htmlspecialchars(mb_substr($text, 0, $length), ENT_QUOTES) . '...';
			$length--;
		} while (mb_strlen($escaped) > $_max && $length > 0);
		return $escaped;
	}

	/*
	* Message brut : quelques éléments en JSON, limité à 127 caractères (historique)
	* sourceNumber si le numéro est visible, sinon sourceUuid ; le nom est raccourci si nécessaire
	*/
	private static function buildRaw($_sourceNumber, $_sourceUuid, $_sourceName, $_timestamp, $_max = 127) {
		$datas = array();
		if ($_sourceNumber != '') {
			$datas['sourceNumber'] = $_sourceNumber;
		} elseif ($_sourceUuid != '') {
			$datas['sourceUuid'] = htmlspecialchars($_sourceUuid, ENT_QUOTES);
		}
		$datas['timestamp'] = $_timestamp;
		$datas['sourceName'] = $_sourceName;
		// valeurs déjà échappées en HTML : pas besoin des options JSON_HEX_*, qui allongeraient la chaîne
		$json = json_encode($datas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		while (mb_strlen($json) > $_max && $datas['sourceName'] != '') {
			// on raccourcit le nom sans laisser d'entité HTML coupée à la fin
			$datas['sourceName'] = preg_replace('/&[a-z0-9#]*$/i', '', mb_substr($datas['sourceName'], 0, -1));
			$json = json_encode($datas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		return $json;
	}

	/*
	* Nom de fichier accepté par l'API dans une data URI (sans guillemets ni séparateurs)
	*/
	private static function cleanFilename($_filename) {
		$filename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_filename));
		$filename = ltrim($filename, '.');
		return ($filename == '') ? 'file' : $filename;
	}

	/*     * **********************Getteur Setteur*************************** */

	// "styled" demande à l'API d'interpréter le balisage du message : **gras**, *italique*, ~barré~,
	// `monospace`, ||spoiler||. Activé par la case "Mise en forme" du scénario (options styled = 1)
	// ou par code (text_mode = styled). Défaut "normal", donc aucun changement pour les envois existants.
	public static function getTextMode($_options) {
		if (isset($_options['text_mode']) && $_options['text_mode'] === 'styled') {
			return 'styled';
		}
		if (isset($_options['styled']) && $_options['styled'] == 1) {
			return 'styled';
		}
		return 'normal';
	}

	// Destinataires d'un envoi, regroupés par appel à l'API :
	// - option "recipients" (par code) : tableau de numéros et/ou d'identifiants de groupe, prioritaire sur "number".
	//   Une chaîne séparée par des virgules ou points-virgules est aussi acceptée.
	// - sinon option "number" (scénario), sinon le numéro de l'équipement (message à soi-même).
	// L'API refuse de mélanger numéros et groupes dans une même requête : tous les numéros partent
	// en un seul appel (un message individuel à chacun), chaque groupe en un appel séparé.
	public static function getRecipients($_options, $_sender) {
		$recipients = array();
		if (isset($_options['recipients'])) {
			$list = $_options['recipients'];
			if (is_string($list)) {
				$list = preg_split('/[,;]/', $list);
			}
			if (is_array($list)) {
				foreach ($list as $recipient) {
					if (is_scalar($recipient) && trim((string) $recipient) != '') {
						$recipients[] = trim((string) $recipient);
					}
				}
			}
		}
		if (count($recipients) == 0) {
			$number = (isset($_options['number']) && is_scalar($_options['number'])) ? trim((string) $_options['number']) : '';
			$recipients[] = ($number != '') ? $number : $_sender;
		}
		$numbers = array();
		$batches = array();
		foreach (array_unique($recipients) as $recipient) {
			if (strpos($recipient, 'group.') === 0) {
				$batches[] = array($recipient);
			} else {
				$numbers[] = $recipient;
			}
		}
		if (count($numbers) > 0) {
			array_unshift($batches, $numbers);
		}
		return $batches;
	}

	// Envoi de $_data à chaque lot de destinataires renvoyé par getRecipients()
	private static function sendToRecipients($_data, $_batches, $_timeout, $_logTag) {
		foreach ($_batches as $recipients) {
			$_data['recipients'] = $recipients;
			try {
				$result = self::callApi('POST', '/v2/send', $_data, $_timeout);
				log::add(__CLASS__, 'debug', '[' . $_logTag . '] ' . implode(', ', $recipients) . ' : ' . $result);
			} catch (Exception $e) {
				log::add(__CLASS__, 'error', '[' . $_logTag . '] ' . implode(', ', $recipients) . ' : ' . $e->getMessage());
			}
		}
	}

	public function send($options) {
		log::add(__CLASS__, 'debug', '[send Options] ' . json_encode($options));
		$sender = trim($this->getConfiguration('numero'));
		$data = array(
			'message' => isset($options['message']) ? trim($options['message']) : '',
			'number' => $sender,
			'text_mode' => self::getTextMode($options)
		);
		self::sendToRecipients($data, self::getRecipients($options, $sender), 30, 'ENVOI MESSAGE');
	}

	public function removeLocalDevice() {
		$sender = trim($this->getConfiguration('numero'));
		// ATTENTION SURTOUT PAS delete_account à true, ça supprime le compte des serveurs signal aussi
		$data = array('delete_account' => false, 'delete_local_data' => true);
		try {
			self::callApi('POST', '/v1/unregister/' . rawurlencode($sender), $data);
			log::add(__CLASS__, 'debug', '[REMOVE NUMBER] ' . $sender);
		} catch (Exception $e) {
			log::add(__CLASS__, 'warning', '[REMOVE NUMBER] ' . $e->getMessage());
		}
	}

	public function syncContacts() {
		$sender = trim($this->getConfiguration('numero'));
		if ($sender == '') {
			return;
		}
		try {
			$arrContacts = json_decode(self::callApi('GET', '/v1/identities/' . rawurlencode($sender)));
		} catch (Exception $e) {
			log::add(__CLASS__, 'warning', '[GET CONTACTS] ' . $e->getMessage());
			return;
		}
		if (!is_array($arrContacts)) {
			return;
		}
		$savedContactList = $this->getConfiguration('contactsList');
		if (empty($savedContactList)) {
			$savedContactList = array();
		}
		foreach ($arrContacts as $contact) {
			if (empty($contact->number) || $contact->number == $sender) { // évite d'ajouter son propre numéro ou un vide (numéro masqué)
				continue;
			}
			if (in_array($contact->number, array_column($savedContactList, 'number'))) { // déjà synchronisé
				continue;
			}
			$newContact = array('number' => $contact->number, 'name' => '', 'display' => false);
			log::add(__CLASS__, 'debug', '[GET CONTACTS] Sauvegarde contact: ' . json_encode($newContact));
			$savedContactList[] = $newContact;
		}
		$this->setConfiguration('contactsList', $savedContactList);
		$this->save(true); // force enregistrement car on est dans le postSave()
	}

	public function normalReceive() {
		$number = trim($this->getConfiguration('numero'));
		if ($number == '') {
			return;
		}
		try {
			$result = self::callApi('GET', '/v1/receive/' . rawurlencode($number), null, 120);
		} catch (Exception $e) {
			log::add(__CLASS__, 'warning', '[RECEIVE] ' . $e->getMessage());
			return;
		}
		log::add(__CLASS__, 'debug', '[RETOUR RECEIVE] ' . $result);
		$arrayMsg = json_decode($result);
		if (!is_array($arrayMsg)) {
			return;
		}
		foreach ($arrayMsg as $received) {
			self::processReceived($received);
		}
	}

	public function sendFile($options) {
		log::add(__CLASS__, 'debug', '[sendFile Options] ' . json_encode($options));
		$file = '';
		if (isset($options['file'])) {
			$file = ($options['file'] == '') ? 'error' : $options['file'];
		} elseif (isset($options['files'])) {
			// 1 seule pièce jointe, à voir si possibilité de multiples fichiers dans le futur
			$file = (!is_array($options['files']) || count($options['files']) == 0) ? 'error' : $options['files'][0];
		}
		if ($file == 'error') { // quand on passe une commande et qu'elle est en erreur
			log::add(__CLASS__, 'warning', __('Erreur sur la commande utilisée pour envoyer un fichier', __FILE__));
			return;
		}

		$sender = trim($this->getConfiguration('numero'));
		$data = array(
			'message' => isset($options['message']) ? trim($options['message']) : '',
			'number' => $sender,
			'text_mode' => self::getTextMode($options)
		);

		if ($file != '') {
			// si c'est une url il ne faut pas récupérer les éventuels arguments pour le nom du fichier
			$filename = (substr($file, 0, 4) == 'http') ? basename(parse_url($file, PHP_URL_PATH)) : basename($file);
			$contentFile = @file_get_contents($file);
			if ($contentFile === false || strlen($contentFile) == 0) {
				log::add(__CLASS__, 'warning', __('Fichier vide ou introuvable, pas d\'envoi possible', __FILE__) . ' : ' . $file);
				return;
			}
			$finfo = new finfo(FILEINFO_MIME_TYPE);
			$mime = $finfo->buffer($contentFile);
			if ($mime === false || $mime == '') {
				$mime = 'application/octet-stream';
			}
			log::add(__CLASS__, 'debug', '[ENVOI FICHIER] ' . $filename . ' (' . $mime . ', ' . round(strlen($contentFile) / 1024 / 1024, 2) . 'Mo)');
			$data['base64_attachments'] = array('data:' . $mime . ';filename=' . self::cleanFilename($filename) . ';base64,' . base64_encode($contentFile));
			unset($contentFile);
		}

		self::sendToRecipients($data, self::getRecipients($options, $sender), 120, 'ENVOI FICHIER');
	}

}

class signalCmd extends cmd {

	// Exécution d'une commande
    public function execute($_options = array()) {

        if ($this->getType() != 'action')
            return;

        $options = array();

        if (isset($_options['file']))
            $options = arg2array($_options['file']);

        if (isset($options['rtspVideo'])) {
            $save = jeedom::getTmpFolder('signal') . '/signal_' . $this->getId() . '.mp4';
            if (file_exists($save)) {
                unlink($save);
            }
            $cmd = 'ffmpeg -rtsp_transport tcp -loglevel fatal -i ' . escapeshellarg($options['rtspVideo']) . ' -c:v copy -bsf:a aac_adtstoasc -y -t 10 -movflags faststart ' . escapeshellarg($save);
            shell_exec($cmd);
            unset($_options['file']);
            $_options['files'][] = $save;
        }

        $eqLogic = $this->getEqLogic(); // Récupération de l’eqlogic

        switch ($this->getLogicalId()) {
            case 'sendMessage':
            $eqLogic->send($_options);
            break;
            case 'sendFile':
            $eqLogic->sendFile($_options);
            break;
            default:
            throw new Exception(__('Commande inconnue', __FILE__) . ' : ' . $this->getLogicalId());
        }
    }


    public function getWidgetTemplateCode($_version = 'dashboard', $_clean = true, $_widgetName = '') {
        $data = null;
        if ($_version != 'scenario') 
            return parent::getWidgetTemplateCode($_version, $_clean, $_widgetName);
        if ($this->getConfiguration('type') == 'sendWithAttachements')
            $data = translate::exec(getTemplate('core', 'scenario', 'cmd.sendWithAttachements', 'signal'), 'plugins/signal/core/template/scenario/cmd.sendWithAttachements.html');
        if ($this->getConfiguration('type') == 'send')
            $data = translate::exec(getTemplate('core', 'scenario', 'cmd.send', 'signal'), 'plugins/signal/core/template/scenario/cmd.send.html');

        if (!is_null($data)) {
            $eqLogics = eqLogic::byType('signal'); // on récup les numéros enregistrés
            $optionsNumbers = "";
            $optionsGroups = "";
          	$optionsContacts = "";
            foreach($eqLogics as $eqLogic) {
                if($eqLogic->getIsEnable()) { // que les actifs
                    $number = $eqLogic->getConfiguration('numero');
                    $group = $eqLogic->getConfiguration('id');
                  	$contacts = $eqLogic->getConfiguration('contactsList');
                  
                    if(!empty($number))
                        $optionsNumbers .= '<option value="' . htmlspecialchars($number, ENT_QUOTES) . '">' . htmlspecialchars($number) . ' ( ' . htmlspecialchars($eqLogic->getName()) . ' )</option>';
                  
                    if(!empty($group))
                        $optionsGroups .= '<option value="' . htmlspecialchars($group, ENT_QUOTES) . '">' . htmlspecialchars($eqLogic->getName()) . '</option>';
                  
                  	if(!empty($contacts)) {
                      	// on filtre pour avoir que ceux à afficher
                      	$contacts = array_filter($contacts, function($k) {
                            return !empty($k['display']);
                          });
                      	foreach($contacts as $contact) {  	                          
                      		$optionsContacts .= '<option value="' . htmlspecialchars($contact['number'], ENT_QUOTES) . '">' . htmlspecialchars($contact['number']) . ' ( ' . htmlspecialchars($contact['name']) . ' )</option>';
                        }
                      }
                  	
                }
            }

            if(empty($optionsNumbers))
                $optionsNumbers = '<option value="">' . __('Aucun équipement détecté', __FILE__) . '</option>';

            if(!empty($optionsGroups))
                $optionsNumbers .= '<optgroup label="' . __('Groupes', __FILE__) . '">' . $optionsGroups . '</optgroup>';
          
          	if(!empty($optionsContacts))
              	$optionsNumbers .= '<optgroup label="' . __('Contacts', __FILE__) . '">' . $optionsContacts . '</optgroup>';

            $data = str_replace("#possibleNumbers#", $optionsNumbers, $data);
            if (!is_array($data)) {
                return array('template' => $data, 'isCoreWidget' => false);
            }
        }
        return parent::getWidgetTemplateCode($_version, $_clean, $_widgetName);
    }
	/*     * **********************Getteur Setteur*************************** */

}