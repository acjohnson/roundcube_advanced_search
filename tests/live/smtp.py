#!/usr/bin/env python3
"""Capture SMTP locally; never relay mail outside the test environment."""

import argparse
import asyncio
import signal
from pathlib import Path

from aiosmtpd.controller import Controller


class Capture:
    def __init__(self, output):
        self.output = Path(output)
        self.output.mkdir(parents=True, exist_ok=True)
        self.count = 0

    async def handle_DATA(self, server, session, envelope):
        self.count += 1
        (self.output / f'{self.count:04d}.eml').write_bytes(envelope.original_content)
        print(f'SMTP accepted {envelope.mail_from} -> {envelope.rcpt_tos}', flush=True)
        return '250 Message accepted'


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--port', type=int, required=True)
    parser.add_argument('--output', required=True)
    args = parser.parse_args()
    controller = Controller(Capture(args.output), hostname='127.0.0.1', port=args.port)
    controller.start()
    print(f'SMTP capture: 127.0.0.1:{args.port}', flush=True)
    loop = asyncio.get_event_loop()
    for name in (signal.SIGINT, signal.SIGTERM):
        loop.add_signal_handler(name, loop.stop)
    try:
        loop.run_forever()
    finally:
        controller.stop()
        loop.close()


if __name__ == '__main__':
    main()
