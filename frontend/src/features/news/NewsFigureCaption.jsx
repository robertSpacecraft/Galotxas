import styles from './NewsBlocks.module.css';

export const NewsFigureCaption = ({ image }) => (
  image.caption || image.credit ? (
    <figcaption className={styles.caption}>
      {image.caption ? <span>{image.caption}</span> : null}
      {image.credit ? <span className={styles.credit}>{image.credit}</span> : null}
    </figcaption>
  ) : null
);
