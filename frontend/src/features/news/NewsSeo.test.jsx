import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Link, Route, Routes } from 'react-router-dom';
import { NotFoundPage } from '../../pages/NotFound/NotFoundPage';
import { createPublicSiteConfig } from '../../seo/seoConfig';
import { renderWithProviders } from '../../test/renderWithProviders';
import NewsDetailPage from './NewsDetailPage';
import NewsIndexPage from './NewsIndexPage';
import { useNewsArticle } from './useNewsArticle';
import { useNewsList } from './useNewsList';

vi.mock('./useNewsArticle', () => ({
  useNewsArticle: vi.fn(),
}));

vi.mock('./useNewsList', () => ({
  useNewsList: vi.fn(),
}));

const config = createPublicSiteConfig({
  VITE_PUBLIC_SITE_URL: 'https://example.test',
  VITE_PUBLIC_INDEXING_ENABLED: 'true',
});

const managedSelector = [
  'meta[name="description"]',
  'meta[name="robots"]',
  'link[rel="canonical"]',
  'meta[property^="og:"]',
  'meta[name^="twitter:"]',
  'meta[property="article:published_time"]',
  'script[data-public-seo-jsonld]',
].join(', ');

const article = {
  slug: 'cronica-final',
  title: 'Crónica de la final',
  excerpt: 'Resumen público de la final.',
  body: 'Cuerpo público.',
  published_at: '2026-08-21T10:00:00+00:00',
  seo_title: 'Final de Galotxas',
  seo_description: 'Descripción SEO editorial.',
  image: {
    url: 'https://api.example.test/api/v1/news/cronica-final/image',
    width: 1600,
    height: 900,
    alt: 'Pelota sobre una pista vacía.',
    credit: null,
  },
  social_image: {
    url: 'https://api.example.test/api/v1/news/cronica-final/social/0123456789abcdef',
    width: 1200,
    height: 630,
    alt: 'Pelota sobre una pista vacía.',
  },
};

const defaultImage = 'https://example.test/media/social/club-galotxes.jpg';
const social = () => Object.fromEntries(
  [...document.head.querySelectorAll('meta[property], meta[name^="twitter:"]')]
    .map((element) => [element.getAttribute('property') ?? element.name, element.content]),
);

describe('News SEO', () => {
  beforeEach(() => {
    document.head.querySelectorAll(managedSelector).forEach((element) => element.remove());
    document.title = 'Galotxas base';
    useNewsList.mockReturnValue({
      articles: [],
      meta: null,
      status: 'empty',
      loadMoreStatus: 'idle',
      error: null,
      loadMoreError: null,
      reload: vi.fn(),
      loadMore: vi.fn(),
    });
  });

  afterEach(() => {
    document.head.querySelectorAll(managedSelector).forEach((element) => element.remove());
  });

  it('publishes stable canonical website metadata for the index', async () => {
    renderWithProviders(<NewsIndexPage />, { route: '/noticias', seoConfig: config });

    await waitFor(() => expect(document.title).toBe('Noticias | Club Galotxes Monòver'));
    expect(document.head.querySelector('link[rel="canonical"]'))
      .toHaveAttribute('href', 'https://example.test/noticias');
    expect(document.head.querySelector('meta[name="robots"]'))
      .toHaveAttribute('content', 'index, follow');
    expect(document.head.querySelector('meta[property="og:type"]'))
      .toHaveAttribute('content', 'website');
  });

  it('publishes article canonical, OG fields and a minimal organization-owned JSON-LD graph', async () => {
    useNewsArticle.mockReturnValue({ article, status: 'content', error: null, reload: vi.fn() });
    renderWithProviders(<NewsDetailPage />, {
      route: '/noticias/cronica-final',
      routePath: '/noticias/:slug',
      seoConfig: config,
    });

    await waitFor(() => expect(document.title).toBe('Final de Galotxas | Club Galotxes Monòver'));
    expect(document.head.querySelector('link[rel="canonical"]'))
      .toHaveAttribute('href', 'https://example.test/noticias/cronica-final');
    expect(document.head.querySelector('meta[property="og:type"]'))
      .toHaveAttribute('content', 'article');
    expect(social()).toMatchObject({
      'og:title': article.seo_title,
      'og:description': article.seo_description,
      'og:url': 'https://example.test/noticias/cronica-final',
      'og:image': article.social_image.url,
      'og:image:width': '1200',
      'og:image:height': '630',
      'og:image:alt': article.social_image.alt,
      'article:published_time': article.published_at,
      'twitter:card': 'summary_large_image',
      'twitter:image': article.social_image.url,
    });

    const jsonLd = JSON.parse(
      document.head.querySelector('script[data-public-seo-jsonld]').textContent,
    );
    expect(jsonLd).toEqual({
      '@context': 'https://schema.org',
      '@type': 'NewsArticle',
      headline: article.title,
      description: article.seo_description,
      datePublished: article.published_at,
      image: article.image.url,
      mainEntityOfPage: 'https://example.test/noticias/cronica-final',
      author: { '@type': 'Organization', name: 'Club Galotxes Monòver' },
      publisher: { '@type': 'Organization', name: 'Club Galotxes Monòver' },
    });
    expect(jsonLd).not.toHaveProperty('logo');
  });

  it.each(['loading', 'error', 'invalid'])('keeps the %s detail state noindex and article-free', async (status) => {
    useNewsArticle.mockReturnValue({
      article: null,
      status,
      error: status === 'loading' ? null : 'Error controlado.',
      reload: vi.fn(),
    });
    renderWithProviders(<NewsDetailPage />, {
      route: '/noticias/cronica-final',
      routePath: '/noticias/:slug',
      seoConfig: config,
    });

    await waitFor(() => expect(document.head.querySelector('meta[name="robots"]'))
      .toHaveAttribute('content', 'noindex, follow'));
    expect(document.head.querySelector('link[rel="canonical"]')).toBeNull();
    expect(social()).toMatchObject({ 'og:type': 'website', 'og:image': defaultImage });
    expect(document.head.querySelector('script[data-public-seo-jsonld]')).toBeNull();
  });

  it('cleans article metadata when navigating to a non-indexable state', async () => {
    const user = userEvent.setup();
    useNewsArticle.mockReturnValue({ article, status: 'content', error: null, reload: vi.fn() });
    renderWithProviders(
      <Routes>
        <Route path="/noticias/:slug" element={<NewsDetailPage />} />
        <Route path="/noticias" element={<NotFoundPage />} />
      </Routes>,
      { route: '/noticias/cronica-final', seoConfig: config },
    );
    await waitFor(() => expect(document.head.querySelector('meta[property="og:image"]'))
      .toHaveAttribute('content', article.social_image.url));

    await user.click(screen.getByRole('link', { name: 'Volver a Noticias' }));

    await waitFor(() => expect(document.title)
      .toBe('Página no encontrada | Club Galotxes Monòver'));
    expect(document.head.querySelector('link[rel="canonical"]')).toBeNull();
    expect(social()).toMatchObject({ 'og:type': 'website', 'og:image': defaultImage });
    expect(social()).not.toHaveProperty('og:url');
    expect(social()).not.toHaveProperty('article:published_time');
    expect(document.head.querySelector('script[data-public-seo-jsonld]')).toBeNull();
  });

  it('replaces every social tag when moving between two articles', async () => {
    const user = userEvent.setup();
    const other = {
      ...article,
      slug: 'otra',
      title: 'Otra noticia',
      seo_title: null,
      seo_description: null,
      social_image: { ...article.social_image, url: article.social_image.url.replace('cronica-final', 'otra') },
    };
    useNewsArticle.mockImplementation((slug) => ({
      article: slug === 'otra' ? other : article,
      status: 'content',
      error: null,
      reload: vi.fn(),
    }));
    renderWithProviders(
      <>
        <Link to="/noticias/otra">Otra</Link>
        <Routes><Route path="/noticias/:slug" element={<NewsDetailPage />} /></Routes>
      </>,
      { route: '/noticias/cronica-final', seoConfig: config },
    );
    await waitFor(() => expect(social()['og:title']).toBe(article.seo_title));

    await user.click(screen.getByRole('link', { name: 'Otra' }));

    await waitFor(() => expect(social()['og:title']).toBe('Otra noticia'));
    expect(social()).toMatchObject({
      'og:description': other.excerpt,
      'og:url': 'https://example.test/noticias/otra',
      'og:image': other.social_image.url,
      'twitter:title': 'Otra noticia',
    });
    const keys = [...document.head.querySelectorAll('meta[property], meta[name]')]
      .map((element) => element.getAttribute('property') ?? element.name);
    expect(new Set(keys).size).toBe(keys.length);
  });

  it('shares article metadata without indexing it when indexing is disabled', async () => {
    useNewsArticle.mockReturnValue({ article, status: 'content', error: null, reload: vi.fn() });
    renderWithProviders(<NewsDetailPage />, {
      route: '/noticias/cronica-final',
      routePath: '/noticias/:slug',
      seoConfig: createPublicSiteConfig({ VITE_PUBLIC_SITE_URL: 'https://staging.example.test' }),
    });

    await waitFor(() => expect(social()['og:type']).toBe('article'));
    expect(social()['og:url']).toBe('https://staging.example.test/noticias/cronica-final');
    expect(document.head.querySelector('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
    expect(document.head.querySelector('link[rel="canonical"]')).toBeNull();
    expect(document.head.querySelector('script[data-public-seo-jsonld]')).toBeNull();
  });
});
