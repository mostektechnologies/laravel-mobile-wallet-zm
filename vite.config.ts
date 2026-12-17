import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
  plugins: [react()],
  build: {
    lib: {
      entry: 'resources/js/components/payment-form.tsx',
      formats: ['es'],
      fileName: () => 'payment-form.js',
    },
    rolldownOptions: { external: ['react', 'react/jsx-runtime', 'axios'] },
  },
});
