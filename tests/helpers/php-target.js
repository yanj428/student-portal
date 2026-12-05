// Runs the existing test suite against the PHP version of the site:
//   node --require ./tests/helpers/php-target.js --test tests/**/*.test.js
// Every `require('../server/server')` gets a PHP server started for that
// test file instead of the Express app, and the tests keep using the Node db module
// directly, against the same DATA_DIR the PHP server uses.
const Module = require('module');
const path = require('path');
const { spawn, execFileSync } = require('child_process');

const root = path.resolve(__dirname, '..', '..');
const serverModule = path.join(root, 'server', 'server.js');
let address = null;

function start() {
  // A port the system says is free, so test files running side by side never
  // share a server (and with it each other's data).
  const port = Number(execFileSync('php', ['-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];']));
  const child = spawn('php', ['-d', 'upload_max_filesize=12M', '-d', 'post_max_size=14M', '-S', `127.0.0.1:${port}`, '-t', 'public', 'scripts/php/dev-router.php'], {
    cwd: root,
    env: { ...process.env, PHP_CLI_SERVER_WORKERS: '4' },
    stdio: ['ignore', 'ignore', process.env.PHP_LOG ? 'inherit' : 'ignore'],
  });
  child.unref(); // the test file can still finish and exit
  process.on('exit', () => child.kill());
  const deadline = Date.now() + 5000;
  for (;;) {
    try {
      execFileSync('php', ['-r', `exit(@fsockopen("127.0.0.1", ${port}) ? 0 : 1);`]);
      break;
    } catch {
      if (Date.now() > deadline) throw new Error('PHP server did not start');
    }
  }
  // Shaped like a listening http.Server, which supertest accepts in place of
  // an app; `listen` is for the one test that starts its own listener.
  const server = { address: () => ({ port }), close: (cb) => cb && cb() };
  server.listen = () => server;
  return server;
}

const originalLoad = Module._load;
Module._load = function (request, parent, isMain) {
  if (parent && Module._resolveFilename(request, parent) === serverModule) {
    address ||= start();
    return address;
  }
  return originalLoad.apply(this, arguments);
};
