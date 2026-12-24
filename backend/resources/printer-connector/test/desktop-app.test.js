// How the Vynerix desktop app runs this service: its files in a folder it names, and stopping with the app.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');

const SCRIPT = path.join(__dirname, '..', 'server.js');

/** A port nothing uses. Port 5001 is never touched: a real connector may be running on this computer. */
function freePort() {
  return new Promise((resolve) => {
    const probe = net.createServer().listen(0, '127.0.0.1', () => {
      const { port } = probe.address();
      probe.close(() => resolve(port));
    });
  });
}

function health(port, origin) {
  return new Promise((resolve, reject) => {
    http.get({ hostname: '127.0.0.1', port, path: '/health', headers: origin ? { Origin: origin } : {} }, (res) => {
      res.resume();
      resolve(res.statusCode);
    }).on('error', reject);
  });
}

async function untilUp(port) {
  for (let i = 0; i < 100; i += 1) {
    try { return await health(port); } catch { await new Promise(resolve => setTimeout(resolve, 50)); }
  }
  throw new Error('The connector did not start');
}

const start = (port, env) => {
  const child = spawn(process.execPath, [SCRIPT], { env: { ...process.env, PORT: String(port), ...env }, stdio: ['pipe', 'ignore', 'ignore'] });
  child.ended = new Promise(resolve => child.once('exit', code => resolve(code)));
  return child;
};
const within = (promise, ms) => Promise.race([promise, new Promise(resolve => setTimeout(() => resolve('still running'), ms))]);

test('keeps its files in the folder the desktop app names, and reads the trusted address from there', async () => {
  const home = fs.mkdtempSync(path.join(os.tmpdir(), 'vynerix-connector-'));
  const data = path.join(home, 'print-connector'); // not there yet: the service makes it
  const port = await freePort();
  const child = start(port, { VYNERIX_CONNECTOR_DATA_DIR: data });
  try {
    assert.equal(await untilUp(port), 200);
    assert.equal(await health(port, 'https://shop.example.com'), 403);
    fs.writeFileSync(path.join(data, 'trusted_sites.json'), JSON.stringify({ origins: ['https://shop.example.com'] }));
    assert.equal(await health(port, 'https://shop.example.com'), 200);
    assert.equal(await health(port, 'https://other.example.com'), 403);

    const socket = new WebSocket(`ws://127.0.0.1:${port}`);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    const answer = new Promise(resolve => { socket.onmessage = resolve; });
    socket.send(JSON.stringify({ action: 'savePrinterRouting', printerRoutes: [{ printer_name: 'Counter printer', printer_function: 'receipt' }] }));
    assert.equal(JSON.parse((await answer).data).Success, true);
    socket.close();
    const saved = JSON.parse(fs.readFileSync(path.join(data, 'printer_config.json'), 'utf8'));
    assert.equal(saved.printerRoutes[0].printer_name, 'Counter printer');
  } finally {
    child.kill();
    await child.ended;
    fs.rmSync(home, { recursive: true, force: true });
  }
});

test('stops when the desktop app is gone, however it ended', async () => {
  const data = fs.mkdtempSync(path.join(os.tmpdir(), 'vynerix-connector-'));
  const port = await freePort();
  const child = start(port, { VYNERIX_CONNECTOR_DATA_DIR: data, VYNERIX_CONNECTOR_STOP_WITH_PARENT: '1' });
  try {
    await untilUp(port);
    child.stdin.end(); // Windows closes this pipe when the app closes, crashes or is ended in Task Manager
    assert.equal(await within(child.ended, 5000), 0);
  } finally {
    child.kill();
    fs.rmSync(data, { recursive: true, force: true });
  }
});

test('gives up at once when the port is taken, so the desktop app can try again later', async () => {
  const taken = net.createServer();
  await new Promise(resolve => taken.listen(0, '127.0.0.1', resolve));
  const child = start(taken.address().port, { VYNERIX_CONNECTOR_DATA_DIR: os.tmpdir(), VYNERIX_CONNECTOR_STOP_WITH_PARENT: '1' });
  try {
    assert.equal(await within(child.ended, 5000), 1);
  } finally {
    child.kill();
    await new Promise(resolve => taken.close(resolve));
  }
});

test('started without those settings (the .bat installs), it goes on after its input closes', async () => {
  const port = await freePort();
  const child = start(port, {});
  try {
    await untilUp(port);
    child.stdin.end();
    assert.equal(await within(child.ended, 1000), 'still running');
    assert.equal(await health(port), 200);
  } finally {
    child.kill();
    await child.ended;
  }
});
