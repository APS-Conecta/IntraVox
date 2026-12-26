# caddy.py <label> <port> <minutes>: bursts of requests through Caddy with quiet gaps between them; prints the slow ones.
import asyncio, collections, random, sys, time
label, port, end = sys.argv[1], int(sys.argv[2]), time.time() + 60 * float(sys.argv[3])
n, slow, by = 0, [], collections.Counter()
async def one(gap):
    global n
    t = time.time(); r, w = await asyncio.open_connection('127.0.0.1', port)
    w.write(b'GET /probe.txt HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n'); b = b''
    try: b = await asyncio.wait_for(r.read(200), 60)
    except asyncio.TimeoutError: pass
    s = time.time() - t; n += 1; w.close()
    if s > 2 or not b.startswith(b'HTTP/1.1 200'): slow.append((round(gap, 1), round(s, 1), b[9:12].decode()))
async def main():
    gap = 0
    while time.time() < end:
        for k in (30, 6, 30, 6): await asyncio.gather(*[one(gap) for _ in range(k)]); gap = 0  # a page's requests, a few times
        gap = random.choice([8, 12, 17, 20, 25, 29, 36]); by[gap] += 1; await asyncio.sleep(gap)
        for _ in range(3): await one(gap)  # one person's click after the quiet
asyncio.run(main()); c = collections.Counter(g for g, _, _ in slow)
print(label, n, 'requests, slow or failed', len(slow), '| by quiet gap', {g: f'{c[g]} in {by[g]} gaps' for g in sorted(by)}, slow[:25])
