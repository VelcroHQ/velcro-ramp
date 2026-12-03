// Builds style.css for the main site (index, about, contact, 404). Re-run after adding Tailwind
// classes to those pages or js/, otherwise new classes silently do nothing:
//   npx tailwindcss@3.4.1 -c tailwind.config.js -i tailwind.css -o style.css --minify
// merchant/, store/ and goat/ have their own hand-written CSS and are not part of this build.
module.exports = {
  content: ['./index.html', './about.html', './contact.html', './404.html', './js/**/*.js'],
  darkMode: 'class',
  theme: {
    extend: {
      colors: {
        'velcro-green': { DEFAULT: '#a8cf45', dark: '#8fb336' },
        'velcro-navy': '#0d0d59',
        slate: { 750: '#283447' },
      },
      keyframes: {
        fadeIn: { '0%': { opacity: '0' }, '100%': { opacity: '1' } },
      },
      animation: {
        'fade-in': 'fadeIn .3s ease-out',
      },
    },
  },
};
