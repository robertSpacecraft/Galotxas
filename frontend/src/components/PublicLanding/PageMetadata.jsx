import { useEffect } from 'react';
import { useLocation } from 'react-router-dom';
import { useSeoOverride } from '../../seo/SeoOverrideContext';

export const PageMetadata = ({
  title,
  description,
  classification,
  canonicalPath,
  article,
}) => {
  const location = useLocation();
  const { registerOverride } = useSeoOverride();
  const articleHeadline = article?.headline;
  const articlePublishedAt = article?.publishedAt;
  const articleImage = article?.image;
  const articleSocialImage = article?.socialImage;

  useEffect(() => registerOverride(location.pathname, {
    title,
    description,
    ...(classification ? { classification } : {}),
    ...(canonicalPath !== undefined ? { canonicalPath } : {}),
    ...(articleHeadline ? {
      article: {
        headline: articleHeadline,
        publishedAt: articlePublishedAt,
        image: articleImage,
        socialImage: articleSocialImage,
      },
    } : {}),
  }), [
    articleHeadline,
    articleImage,
    articlePublishedAt,
    articleSocialImage,
    canonicalPath,
    classification,
    description,
    location.pathname,
    registerOverride,
    title,
  ]);

  return null;
};
