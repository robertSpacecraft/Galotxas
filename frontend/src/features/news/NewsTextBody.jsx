import styles from './NewsPages.module.css';

/** Noticias tradicionales y, como respaldo, la proyección textual de las noticias por bloques. */
export const NewsTextBody = ({ body }) => {
  const paragraphs = body
    .split(/\r?\n\s*\r?\n/u)
    .map((paragraph) => paragraph.trim())
    .filter(Boolean);

  return (
    <div className={styles.body}>
      {paragraphs.map((paragraph, index) => <p key={index}>{paragraph}</p>)}
    </div>
  );
};
