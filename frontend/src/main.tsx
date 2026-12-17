import { MantineProvider, createTheme } from '@mantine/core';
import { createRoot } from 'react-dom/client';
import '@mantine/core/styles.css';
import 'maplibre-gl/dist/maplibre-gl.css';
import { App } from './App';
import './styles.css';

const theme = createTheme({
  fontFamily: 'Inter, "Segoe UI", system-ui, sans-serif',
  defaultRadius: 'md',
  primaryColor: 'teal',
});

createRoot(document.getElementById('root')!).render(
  <MantineProvider theme={theme}>
    <App />
  </MantineProvider>,
);
