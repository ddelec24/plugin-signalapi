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

const http = require('http');
const https = require('https');
const fs = require('fs');

var Jeedom = {}
Jeedom.log = {}
Jeedom.com = {}

/***************************ARGS*******************************/

Jeedom.getArgs = function() {
  var result = {}
  var args = process.argv.slice(2,process.argv.length);
  for (var i = 0, len = args.length; i < len; i++) {
    if (args[i].slice(0,2) === '--') {
      result[args[i].slice(2,args[i].length)] = args[i + 1]
    }
  }
  return result
}

/***************************LOGS*******************************/

Jeedom.log.setLevel = function(_level){
  var convert = {debug  : 0,info : 10,notice : 20,warning : 30,error : 40,critical : 50,none : 60}
  Jeedom.log.level = convert[_level]
}

Jeedom.log.write = function(_level, _log){
  console.log('['+(new Date().toISOString().replace(/T/, ' ').replace(/\..+/, ''))+']['+_level+'] : '+_log)
}

Jeedom.log.debug = function(_log){
  if(Jeedom.log.level <= 0){
    Jeedom.log.write('DEBUG', _log)
  }
}

Jeedom.log.info = function(_log){
  if(Jeedom.log.level <= 10){
    Jeedom.log.write('INFO', _log)
  }
}

Jeedom.log.error = function(_log){
  if(Jeedom.log.level <= 40){
    Jeedom.log.write('ERROR', _log)
  }
}

/***************************PID*******************************/

Jeedom.write_pid = function(_file){
  fs.writeFile(_file, process.pid.toString(), function(err) {
    if(err) {
      Jeedom.log.error("Can't write pid file : "+err);
      process.exit()
    }
  });
}

/***************************COM*******************************/

Jeedom.com.config = function(_apikey,_callback){
  Jeedom.com.apikey = _apikey;
  Jeedom.com.callback = _callback;
}

// envoi d'un objet JSON à jeedom (callback du plugin), _done(error, statusCode)
Jeedom.com.post = function(_data, _done){
  var url = new URL(Jeedom.com.callback);
  url.searchParams.set('apikey', Jeedom.com.apikey);
  var body = JSON.stringify(_data);
  var client = (url.protocol == 'https:') ? https : http;
  var req = client.request(url, {
    method: 'POST',
    headers: {'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body)},
    timeout: 30000,
    rejectUnauthorized: false // certificat auto-signé possible sur l'accès interne
  }, function(res){
    res.resume();
    _done(null, res.statusCode);
  });
  req.on('timeout', function(){
    req.destroy(new Error('timeout'));
  });
  req.on('error', function(err){
    _done(err, 0);
  });
  req.end(body);
}

Jeedom.com.send_change_immediate = function(_changes){
  Jeedom.log.debug('Send data to jeedom : '+JSON.stringify(_changes));
  Jeedom.com.post(_changes, function(error, statusCode){
    if(error || statusCode != 200){
      Jeedom.log.error('Error on send to jeedom : '+(error ? error.message : 'HTTP '+statusCode));
    }
  });
}

Jeedom.com.test = function(){
  Jeedom.com.post({}, function(error, statusCode){
    if(error || statusCode != 200){
      Jeedom.log.error('Callback error. Please check your network configuration page : '+(error ? error.message : 'HTTP '+statusCode));
      process.exit();
    }
  });
}

/***************************EXPORTS*******************************/

exports.getArgs = Jeedom.getArgs;
exports.log = Jeedom.log;
exports.write_pid = Jeedom.write_pid;
exports.com = Jeedom.com;
