import { addWords } from '@/lib/dictionary';

/** The admin panel has every line: a package may name its own entries of it with a key that only a member's page says. */
addWords(import.meta.glob<Record<string, string>>('/lang/*.json', { eager: true, import: 'default', query: '?carried' }));
