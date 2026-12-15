/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{vue,js,ts,jsx,tsx}'],
  theme: {
    extend: {
      colors: {
        tide: {
          primary: '#405CFF',
          'primary-hover': '#314AE6',
          bg: '#F5F6F9',
          card: '#FFFFFF',
          text: '#20232B',
          muted: '#9096A5',
          border: '#E8EAF0',
        },
      },
    },
  },
  plugins: [],
}
