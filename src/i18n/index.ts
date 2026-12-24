import { createI18n } from 'vue-i18n'
import de from './locales/de.ts'
import en from './locales/en.ts'

export default createI18n({
  legacy: false,
  locale: 'en',
  fallbackLocale: 'en',
  messages: {
    en,
    de,
  },
})
