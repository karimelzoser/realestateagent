import os


def env(name: str, default: str | None = None) -> str | None:
    return os.environ.get(name, default)


DATABASE_URL = env("DATABASE_URL", "postgresql://ask:ask@localhost:5432/ask")
MIGRATE_DATABASE_URL = env("MIGRATE_DATABASE_URL", "") or DATABASE_URL
OPENAI_API_KEY = env("OPENAI_API_KEY", "")
OPENAI_CHAT_MODEL = env("OPENAI_CHAT_MODEL", "gpt-4.1-mini")
OPENAI_EMBED_MODEL = env("OPENAI_EMBED_MODEL", "text-embedding-3-small")
ADMIN_USER = env("ADMIN_USER", "admin")
ADMIN_PASSWORD = env("ADMIN_PASSWORD", "")
AGENT_API_KEY = env("AGENT_API_KEY", "")
EMBED_DIM = 1536
