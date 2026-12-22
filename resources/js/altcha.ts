// Side-effect imports: the `<altcha-widget>` custom element, and its Japanese, which it shows where
// `<html lang>` is ja. English is built in.
import 'altcha';
import 'altcha/i18n/ja';

// The package's 私はロボットではありません breaks before its last character on a phone.
const { i18n } = globalThis.$altcha;
i18n.set('ja', { ...i18n.get('ja'), label: 'ロボットではありません' });
