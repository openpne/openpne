import { BookMarked, CalendarHeart, CircleHelp, Heart, Link2, type LucideIcon, MapPin, Phone, ShoppingCart } from 'lucide-react';

// Named `t` so the i18n scanner, which recognizes keys wrapped by a `t` call, sees the label keys.
const t = (key: string): string => key;

/** What a link of the site's own in the menu may be marked with: App\Support\ModernMenu::ICONS, none of them a section's. */
export const MENU_ICONS: Record<string, { icon: LucideIcon; label: string }> = {
    link: { icon: Link2, label: t('Link') },
    book: { icon: BookMarked, label: t('Book') },
    calendar: { icon: CalendarHeart, label: t('Calendar') },
    map: { icon: MapPin, label: t('Map') },
    phone: { icon: Phone, label: t('Telephone') },
    cart: { icon: ShoppingCart, label: t('Shopping cart') },
    help: { icon: CircleHelp, label: t('Question mark') },
    heart: { icon: Heart, label: t('Heart') },
};
