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
var Jeedom = require('./jeedom/jeedom.js')
const WebSocket = require('ws');

const args = Jeedom.getArgs()
if (typeof args.loglevel == 'undefined') {
  args.loglevel = 'debug'
}
Jeedom.log.setLevel(args.loglevel)

Jeedom.log.info('Start signal')
Jeedom.log.info('Log level on  : ' + args.loglevel)
Jeedom.log.info('Docker server : ' + args.signal_server)

Jeedom.log.info('PID file : ' + args.pid)
Jeedom.log.info('Callback : ' + args.callback)


Jeedom.write_pid(args.pid)
Jeedom.com.config(args.apikey, args.callback)
Jeedom.com.test()

// Réception : un websocket par compte déclaré dans l'API (mode json-rpc, démon signal-cli multi-comptes).
// La liste des comptes est relue régulièrement : un numéro enregistré ou lié est écouté sans redémarrer le démon.
const http = require('http');
const ACCOUNTS_REFRESH = 60 * 1000;
const RECONNECT_DELAY = 10 * 1000;
const sockets = {};

// À chaque démarrage, mise à jour ou redémarrage de la machine, l'API reste injoignable quelques dizaines
// de secondes le temps que le container démarre : ces erreurs passagères restent en debug.
// Une erreur n'est remontée qu'une fois, si l'indisponibilité dure plus de UNAVAILABLE_ALERT.
const UNAVAILABLE_ALERT = 5 * 60 * 1000;
let unavailableSince = null;
let unavailableReported = false;

function apiUnavailable(_context, _message) {
  if (unavailableSince === null) {
    unavailableSince = Date.now();
  }
  const duration = Date.now() - unavailableSince;
  if (!unavailableReported && duration >= UNAVAILABLE_ALERT) {
    unavailableReported = true;
    Jeedom.log.error(_context + ' API Signal injoignable depuis ' + Math.round(duration / 60000) + ' min, vérifiez le container signal dans le plugin Docker Management : ' + _message);
  } else {
    Jeedom.log.debug(_context + ' API Signal injoignable : ' + _message);
  }
}

function apiAvailable() {
  if (unavailableSince === null) {
    return;
  }
  if (unavailableReported) {
    Jeedom.log.info('API Signal de nouveau joignable');
  } else {
    Jeedom.log.debug('API Signal joignable après ' + Math.round((Date.now() - unavailableSince) / 1000) + 's');
  }
  unavailableSince = null;
  unavailableReported = false;
}

Jeedom.log.info('Connect to signal server : ' + args.signal_server);

function refreshAccounts() {
  http.get('http://' + args.signal_server + '/v1/accounts', function(res) {
    let body = '';
    res.on('data', function(chunk) { body += chunk; });
    res.on('end', function() {
      apiAvailable();
      let accounts = [];
      try {
        accounts = JSON.parse(body);
      } catch (e) {
        Jeedom.log.error('[Accounts] Réponse invalide : ' + body);
        return;
      }
      if (!Array.isArray(accounts)) {
        Jeedom.log.error('[Accounts] Réponse inattendue : ' + body);
        return;
      }
      // 0.102 : [{number, aci}] (identifiant = numéro, ou aci pour un compte sans numéro) ; versions antérieures : ["+33..."]
      accounts = accounts.map(function(account) {
        return (typeof account == 'string') ? account : (account.number || account.aci);
      }).filter(function(account) {
        return !!account;
      });
      accounts.forEach(function(number) {
        if (typeof sockets[number] == 'undefined') {
          connect(number);
        }
      });
      // comptes supprimés de l'API : on ferme leur websocket
      Object.keys(sockets).forEach(function(number) {
        if (accounts.indexOf(number) == -1) {
          Jeedom.log.info('[WebSocket] Compte ' + number + ' supprimé, fermeture de la connexion');
          const ws = sockets[number];
          delete sockets[number];
          if (ws) {
            ws.terminate();
          }
        }
      });
    });
  }).on('error', function(e) {
    apiUnavailable('[Accounts]', e.message);
  });
}

function connect(number) {
  const ws = new WebSocket('ws://' + args.signal_server + '/v1/receive/' + encodeURIComponent(number));
  sockets[number] = ws;

  ws.on('open', function() {
    apiAvailable();
    Jeedom.log.info('[WebSocket] Connexion établie pour ' + number);
  });

  ws.on('error', function(e) {
    apiUnavailable('[WebSocket] ' + number + ' :', e.message);
  });

  ws.on('close', function() {
    if (sockets[number] !== ws) { // compte supprimé ou connexion remplacée
      return;
    }
    // pendant une indisponibilité de l'API, les tentatives répétées restent en debug
    const logClose = (unavailableSince === null) ? Jeedom.log.info : Jeedom.log.debug;
    logClose('[WebSocket] Connexion terminée pour ' + number + ', nouvelle tentative dans ' + (RECONNECT_DELAY / 1000) + 's');
    sockets[number] = null;
    setTimeout(function() {
      if (sockets[number] === null) {
        connect(number);
      }
    }, RECONNECT_DELAY);
  });

  ws.on('message', function(msg) {
    if (isValidJSONString(msg.toString())) {
      Jeedom.log.debug('[WebSocket] Message reçu pour ' + number + ' : ' + msg);
      Jeedom.com.send_change_immediate({received: JSON.parse(msg.toString())});
    } else {
      Jeedom.log.debug('[WebSocket] Impossible de lire le message reçu : ' + msg);
    }
  });
}

refreshAccounts();
setInterval(refreshAccounts, ACCOUNTS_REFRESH);

function isValidJSONString(str) {
  try {
    JSON.parse(str)
  } catch (e) {
    return false
  }
  return true
}
