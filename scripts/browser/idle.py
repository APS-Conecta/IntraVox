# idle2.py <label> <host> <port> <from s> <to s> <per s> <rounds>: silent connections of each age, with bursts of requests beside them.
import asyncio, sys, collections, time
label, host, port, a, b, per, rounds = sys.argv[1], sys.argv[2], int(sys.argv[3]), *map(int, sys.argv[4:8])
tot, bad = collections.Counter(), []
async def ask(r, w, path, t):
    w.write(f"GET {path} HTTP/1.1\r\nHost: localhost\r\n\r\n".encode()); await w.drain()
    return await asyncio.wait_for(r.read(200), t)
async def one(t):
    r, w = await asyncio.open_connection(host, port); me = w.get_extra_info('sockname')[1]; await asyncio.sleep(t); k = 'answered'; at = time.strftime('%H:%M:%S', time.gmtime())
    if r.at_eof(): k = 'closed, seen'
    else:
        try: x = await ask(r, w, '/probe.txt', 6); k = 'answered' if x.startswith(b'HTTP/1.1 200') else 'closed on use' if not x else x[:20].decode()
        except asyncio.TimeoutError: k = 'NO ANSWER'
        except OSError as e: k = type(e).__name__
    tot[k] += 1
    if k != 'answered': bad.append((k, round(t, 2), me, at))
    w.close()
async def burst(end):
    async def q():
        try:
            r, w = await asyncio.open_connection(host, port); await ask(r, w, '/s.php', 20); w.close()
        except Exception: tot['burst failed'] += 1
    while time.time() < end: await asyncio.gather(*[q() for _ in range(25)]); await asyncio.sleep(2.5)
async def main():
    for _ in range(rounds): await asyncio.gather(burst(time.time() + b), *[one(s + k / per) for s in range(a, b) for k in range(per)])
asyncio.run(main()); print(label, dict(tot), sorted(bad, key=lambda x: x[1])[:40])
