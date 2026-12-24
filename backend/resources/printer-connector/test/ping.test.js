const { test } = require('node:test');
const assert = require('node:assert/strict');
const net = require('node:net');
const { server } = require('../server');

// A masked ping frame, as a browser sends it.
function pingFrame(payload) {
  const mask = Buffer.from([1, 2, 3, 4]);
  return Buffer.concat([Buffer.from([0x89, 0x80 | payload.length]), mask, Buffer.from(payload.map((byte, i) => byte ^ mask[i % 4]))]);
}

/** Opens a WebSocket on a free port (never 5001) and hands over both ends: the raw client and the server's socket. */
async function withConnection(run) {
  let peer = null;
  const onUpgrade = (req, socket) => { peer = socket; };
  server.on('upgrade', onUpgrade);
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const client = net.connect(server.address().port, '127.0.0.1');
  client.on('error', () => {});
  try {
    client.write('GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n');
    const answer = await new Promise(resolve => client.once('data', resolve));
    assert.match(answer.toString(), /^HTTP\/1\.1 101 /);
    await run(client, peer);
  } finally {
    client.destroy();
    peer?.destroy();
    server.off('upgrade', onUpgrade);
    await new Promise(resolve => server.close(resolve));
  }
}

test('answers a ping with the same data', async () => {
  await withConnection(async (client) => {
    const pong = new Promise(resolve => client.once('data', resolve));
    client.write(pingFrame(Buffer.from('hello')));
    assert.deepEqual(await pong, Buffer.concat([Buffer.from([0x8a, 5]), Buffer.from('hello')]));
  });
});

test('a client that pings without reading the answers cannot fill the memory', async () => {
  await withConnection(async (client, peer) => {
    client.pause();
    const block = Buffer.concat(Array(8000).fill(pingFrame(Buffer.alloc(125)))); // about 1 MB of pings
    let mostWaiting = 0;
    for (let sent = 0; sent < 40; sent += 1) {
      await new Promise(resolve => client.write(block, resolve));
      await new Promise(resolve => setImmediate(resolve));
      mostWaiting = Math.max(mostWaiting, peer.writableLength);
    }
    assert.ok(mostWaiting < 2 * 1024 * 1024, `${mostWaiting} bytes were waiting`);
    assert.equal(peer.destroyed, false);
  });
});
