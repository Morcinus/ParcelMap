import { expect, test } from '@playwright/test';

test('opens parcel details using the local tiles when the basemap is unavailable', async ({ page, request }) => {
  await expect.poll(async () => {
    try {
      return (await request.get('/api/snapshot')).status();
    } catch {
      return 0;
    }
  }, { timeout: 15_000 }).toBe(200);
  await page.route('https://tiles.openfreemap.org/styles/positron', (route) => route.abort());
  await page.goto('/');

  const map = page.getByRole('region', { name: 'Mapa parcel' });
  await expect(map).toHaveAttribute('aria-busy', 'false');
  await expect(page.getByText('Přibližte mapu pro výběr parcely.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Pokrytí' })).toBeVisible();

  const zoomIn = page.getByRole('button', { name: 'Přiblížit' });
  for (let zoom = 13; zoom < 18; zoom++) {
    await zoomIn.click();
    await expect(map).toHaveAttribute('aria-busy', 'false');
  }
  await expect(page.getByText('Klikněte na parcelu v mapě.')).toBeVisible();

  const canvas = map.locator('canvas');
  const bounds = await canvas.boundingBox();
  if (!bounds) throw new Error('Map canvas is not visible');

  await page.mouse.click(bounds.x + bounds.width / 2 - 8, bounds.y + bounds.height / 2);
  const details = page.getByLabel('Údaje o parcele');
  await expect(details.getByText('st. 4678')).toBeVisible();
  await expect(details.getByText('321 m²')).toBeVisible();
  await page.getByRole('button', { name: 'Zavřít detail parcely' }).click();
  await expect(details).toBeHidden();
});
