// @vitest-environment node
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import publicKnowledge from '../../src/generated/knowledge/public-knowledge.json';
import publicLegal from '../../src/generated/legal/public-legal.json';
import { createPublicSiteConfig } from '../../src/seo/seoConfig.js';
import { DEFAULT_SOCIAL_IMAGE } from '../../src/seo/socialMetadata.js';
import { checkPublicSeo } from './check.js';
import {
  createRobotsTxt,
  createSeoAssets,
  createSitemapEntries,
  renderInitialHtmlSeo,
} from './assets.js';

const artifacts = {
  knowledgeArtifact: publicKnowledge,
  legalArtifact: publicLegal,
};
const indexHtml = readFileSync(new URL('../../index.html', import.meta.url), 'utf8');

describe('public SEO assets', () => {
  it('fails closed without a public URL and does not create a sitemap', () => {
    const config = createPublicSiteConfig({});
    const assets = createSeoAssets(config, artifacts);
    const html = renderInitialHtmlSeo(indexHtml, config);

    expect(config).toEqual({ indexingEnabled: false, siteUrl: null });
    expect(html).toContain('<meta name="robots" content="noindex, nofollow" />');
    expect(html).not.toContain('galotxas-public-seo-robots');
    expect(assets.robots).toBe('User-agent: *\nDisallow: /\n');
    expect(assets.sitemap).toBeNull();
  });

  it('requires a non-local HTTPS origin when indexing is enabled', () => {
    expect(() => createPublicSiteConfig({ VITE_PUBLIC_INDEXING_ENABLED: 'true' }))
      .toThrow(/VITE_PUBLIC_SITE_URL es obligatoria/);
    expect(() => createPublicSiteConfig({
      VITE_PUBLIC_INDEXING_ENABLED: 'true',
      VITE_PUBLIC_SITE_URL: 'http://localhost:5173',
    })).toThrow(/URL HTTPS/);
    expect(() => createPublicSiteConfig({
      VITE_PUBLIC_INDEXING_ENABLED: 'true',
      VITE_PUBLIC_SITE_URL: 'https://example.test/?preview=1',
    })).toThrow(/query string/);
  });

  it('creates deterministic canonical-only assets for an enabled test origin', () => {
    const config = createPublicSiteConfig({
      VITE_PUBLIC_INDEXING_ENABLED: 'true',
      VITE_PUBLIC_SITE_URL: 'https://example.test/',
    });
    const first = createSeoAssets(config, artifacts);
    const second = createSeoAssets(config, artifacts);
    const entries = createSitemapEntries(artifacts);
    const html = renderInitialHtmlSeo(indexHtml, config);

    expect(first).toEqual(second);
    expect(html).not.toMatch(/<meta[^>]+name=["']robots["'][^>]*>/i);
    expect(html).not.toContain('noindex');
    expect(html).not.toContain('galotxas-public-seo-robots');
    expect(first.robots).toContain('Sitemap: https://example.test/sitemap.xml');
    expect(first.sitemap).toContain('<loc>https://example.test/</loc>');
    expect(first.sitemap).toContain('<loc>https://example.test/legal/privacidad</loc>');
    expect(first.sitemap).toContain('<loc>https://example.test/noticias</loc>');
    expect(first.sitemap).not.toContain('/noticias/cronica-runtime</loc>');
    expect(first.sitemap).not.toContain('/nosotros</loc>');
    expect(first.sitemap).not.toContain('/contenidos/');
    expect(entries).toHaveLength(53);
  });

  it('runs the complete offline SEO gate', () => {
    expect(checkPublicSeo({ environment: {}, ...artifacts })).toEqual({
      declaredRoutes: 28,
      sitemapEntries: 53,
      indexingEnabled: false,
    });
    expect(createRobotsTxt({ indexingEnabled: false, siteUrl: null }))
      .not.toContain('Sitemap:');
  });

  it('puts one complete set of general social tags in the initial HTML, without og:url', () => {
    const html = renderInitialHtmlSeo(indexHtml, createPublicSiteConfig({
      VITE_PUBLIC_SITE_URL: 'https://staging.example.test',
    }));
    const keys = [...html.matchAll(/<meta (?:name|property)="([^"]+)"/g)].map(([, key]) => key);

    expect(new Set(keys).size).toBe(keys.length);
    expect(html.match(/<title>/g)).toHaveLength(1);
    expect(html).toContain('<meta property="og:title" content="Club Galotxes Monòver" />');
    expect(html).toContain('<meta property="og:description" content="Campeonatos, resultados, rankings, noticias y escuela del Club Galotxes Monòver." />');
    expect(html).toContain('<meta property="og:image" content="https://staging.example.test/media/social/club-galotxes.jpg" />');
    expect(html).toContain('<meta name="twitter:card" content="summary_large_image" />');
    expect(html).toContain('<meta name="robots" content="noindex, nofollow" />');
    expect(html).not.toContain('og:url');
    expect(renderInitialHtmlSeo(indexHtml, createPublicSiteConfig({}))).not.toContain('og:image');
  });

  it('keeps the general social image light, clean and in step with the Home hero', () => {
    const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url));
    const jpeg = read(`public${DEFAULT_SOCIAL_IMAGE.path}`);
    const frame = jpeg.findIndex((byte, index) => byte === 0xff && [0xc0, 0xc2].includes(jpeg[index + 1]));

    expect(jpeg.subarray(0, 3).toString('hex')).toBe('ffd8ff');
    expect([jpeg.readUInt16BE(frame + 7), jpeg.readUInt16BE(frame + 5)]).toEqual([1200, 630]);
    expect(jpeg.length).toBeLessThan(600_000);
    expect(jpeg.includes('Exif')).toBe(false);
    // Si cambia el hero, regenera club-galotxes.jpg a partir de él y actualiza después esta huella.
    expect(createHash('sha256').update(read('src/assets/home/hero-desktop.webp')).digest('hex'))
      .toBe('eed59aaaead3c8306021198bdb4c6009a4cfeb192dd4ccddce6cf8c131c00ba1');
  });
});
