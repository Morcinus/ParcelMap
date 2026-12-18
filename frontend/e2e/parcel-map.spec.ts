import { expect, test } from '@playwright/test';

for (const layout of ['desktop', 'mobile'] as const) {
  test.describe(layout, () => {
    const mobile = layout === 'mobile';
    const viewport = mobile ? { width: 390, height: 844 } : { width: 1280, height: 720 };
    test.use({ viewport, hasTouch: mobile });

    test('opens and closes parcel details without the basemap', async ({ page, request }) => {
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
      const panel = page.getByRole(mobile ? 'dialog' : 'complementary', { name: 'Detail parcely' });
      const coverageHeading = page.getByRole('heading', { name: 'Pokrytí' });
      const mapWidth = () => map.evaluate((element) => element.clientWidth);
      await expect(map).toHaveAttribute('aria-busy', 'false');
      await expect(page.getByText('Přibližte mapu pro výběr parcely.')).toHaveCount(0);
      await expect(coverageHeading).toHaveCount(0);
      await expect(panel).toBeHidden();
      await expect.poll(mapWidth).toBe(viewport.width);

      const zoomIn = page.getByRole('button', { name: 'Přiblížit' });
      for (let zoom = 13; zoom < 18; zoom++) {
        await zoomIn.click();
        await expect(map).toHaveAttribute('aria-busy', 'false');
      }
      await expect(page.getByText('Klikněte na parcelu v mapě.')).toHaveCount(0);
      await expect(panel).toBeHidden();

      const canvas = map.locator('canvas');
      const bounds = await canvas.boundingBox();
      if (!bounds) throw new Error('Map canvas is not visible');

      const x = bounds.x + bounds.width / 2 - 8;
      const y = bounds.y + bounds.height / 2;
      if (mobile) {
        await page.touchscreen.tap(x, y);
      } else {
        await page.mouse.click(x, y);
      }
      await expect(panel).toBeVisible();
      await expect(panel).toBeInViewport();
      const details = panel.getByLabel('Údaje o parcele');
      await expect(details.getByText('st. 4678')).toBeVisible();
      await expect(details.getByText('321 m²')).toBeVisible();
      await expect(details.getByText('Ostatní plocha', { exact: true })).toBeVisible();
      await expect(details.getByText('Ostatní komunikace', { exact: true })).toBeVisible();
      await expect(coverageHeading).toHaveCount(0);
      await expect.poll(() => canvas.boundingBox()).toEqual(bounds);
      if (!mobile) {
        await zoomIn.click({ trial: true });
      }
      await panel.getByRole('button', { name: 'Zavřít detail parcely' }).click();
      await expect(panel).toBeHidden();
      await expect.poll(() => canvas.boundingBox()).toEqual(bounds);
    });
  });
}
