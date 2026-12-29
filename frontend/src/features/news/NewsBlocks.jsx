import { NewsFigureCaption } from './NewsFigureCaption';
import { NewsGallery } from './NewsGallery';
import { NewsImage } from './NewsImage';
import { NewsLink } from './NewsLink';
import styles from './NewsBlocks.module.css';

const renderFragment = ({ text, bold, italic, href }, index) => {
  let content = text;
  if (italic) content = <em>{content}</em>;
  if (bold) content = <strong>{content}</strong>;

  return href
    ? <NewsLink key={index} href={href}>{content}</NewsLink>
    : <span key={index}>{content}</span>;
};

const renderers = {
  heading: ({ level, text }) => {
    const Heading = `h${level}`;

    return <Heading className={styles.heading}>{text}</Heading>;
  },
  text: ({ paragraphs }) => (
    <div className={styles.text}>
      {paragraphs.map((fragments, index) => <p key={index}>{fragments.map(renderFragment)}</p>)}
    </div>
  ),
  image: ({ image }) => (
    <figure className={styles.figure}>
      <NewsImage
        image={image}
        sizes="(max-width: 820px) calc(100vw - 4.5rem), 730px"
        className={styles.image}
      />
      <NewsFigureCaption image={image} />
    </figure>
  ),
  gallery: ({ images }) => <NewsGallery images={images} />,
  list: ({ ordered, items }) => {
    const List = ordered ? 'ol' : 'ul';

    return (
      <List className={styles.list}>
        {items.map((item, index) => <li key={index}>{item}</li>)}
      </List>
    );
  },
  button: ({ label, url }) => <NewsLink className={styles.button} href={url}>{label}</NewsLink>,
  document_link: ({ label, url }) => (
    <NewsLink className={styles.documentLink} href={url}>
      <span className={styles.documentTag}>Documento</span>
      {' '}
      <span>{label}</span>
    </NewsLink>
  ),
};

/** Recibe solo bloques validados por `normalizeNewsBlocks`. */
export const NewsBlocks = ({ blocks }) => (
  <div className={styles.blocks}>
    {blocks.map(({ type, data }, index) => {
      const Block = renderers[type];

      return <Block key={index} {...data} />;
    })}
  </div>
);
