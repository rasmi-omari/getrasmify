"""RASMIFY_API_KEY=... python white_background.py photos/*.jpg"""

import asyncio
import sys
from pathlib import Path

from getrasmify import ApiError, AsyncRasmifyClient, OutOfCreditsError


async def main(paths: list[str]) -> None:
    slots = asyncio.Semaphore(4)

    async def convert(client: AsyncRasmifyClient, path: Path) -> None:
        async with slots:
            image = await client.process(path, "bg", fill="#FFFFFF")
            saved = await client.save(image, path.with_name(f"{path.stem}-white.{image.format}"))
            print(f"{path} -> {saved} ({image.credits_remaining} credits left)")

    async with AsyncRasmifyClient() as client:
        jobs = [convert(client, Path(p)) for p in paths]
        for error in await asyncio.gather(*jobs, return_exceptions=True):
            if isinstance(error, OutOfCreditsError):
                sys.exit(str(error))
            if isinstance(error, ApiError):
                print(f"HTTP {error.status_code}: {error}", file=sys.stderr)
            elif error is not None:
                raise error


asyncio.run(main(sys.argv[1:]))
