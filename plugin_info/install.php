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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

// Fonction exécutée automatiquement après l'installation du plugin
function signal_install() {
	checkDefaults();
}

// Fonction exécutée automatiquement après la mise à jour du plugin
function signal_update() {
  checkDefaults();
  // le choix manuel du mode (normal / json-rpc) et du numéro en écoute n'existe plus : mode déterminé selon l'architecture
  config::remove('jsonrpc', 'signal');
  config::remove('listenNumber', 'signal');
  config::remove('apiMode', 'signal'); // forcera une nouvelle détection
  // le démon n'a plus de serveur socket ni de cycle d'envoi
  config::remove('socketport', 'signal');
  config::remove('cycle', 'signal');
  // depuis signal-cli-rest-api 0.102 (rootless), le compose du container existant doit être régénéré
  try {
    signal::updateDockerContainer();
  } catch (\Throwable $th) {
    log::add('signal', 'error', __('Impossible de mettre à jour le container Signal, relancez l\'installation du container depuis la configuration du plugin', __FILE__) . ' : ' . $th->getMessage());
  }
}

// Fonction exécutée automatiquement après la suppression du plugin
function signal_remove() {
  // suppression du container signal-cli-rest-api et de son équipement Docker Management
  $docker = eqLogic::byLogicalId('1::signal', 'docker2');
  if (is_object($docker)) {
    try {
      $docker->rm();
    } catch (\Throwable $th) {
    }
    $docker->remove();
  }
}

function checkDefaults() {
  $port = config::byKey('port', 'signal');
  if(!$port) {
  	config::save('port', 8099, 'signal');
  }
}