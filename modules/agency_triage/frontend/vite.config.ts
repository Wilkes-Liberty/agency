/// <reference types="vitest/config" />
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = dirname(fileURLToPath(import.meta.url));

export default defineConfig(({ command }) => ({
  plugins: [react()],
  define:
    command === 'build'
      ? { 'process.env.NODE_ENV': JSON.stringify('production') }
      : {},
  build: {
    outDir: resolve(root, '../dist'),
    emptyOutDir: true,
    sourcemap: false,
    target: 'es2022',
    cssCodeSplit: false,
    lib: {
      entry: resolve(root, 'src/main.tsx'),
      name: 'AgencyTriage',
      formats: ['iife'],
      fileName: () => 'triage.js',
    },
    rollupOptions: {
      output: {
        inlineDynamicImports: true,
        assetFileNames: 'triage.[ext]',
      },
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: resolve(root, 'src/test/setup.ts'),
    css: true,
  },
}));
