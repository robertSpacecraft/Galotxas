import { useState } from 'react';
import { NewsFigureCaption } from './NewsFigureCaption';
import { NewsGalleryDialog } from './NewsGalleryDialog';
import { NewsImage } from './NewsImage';
import styles from './NewsBlocks.module.css';

export const NewsGallery = ({ images }) => {
  const [openIndex, setOpenIndex] = useState(null);

  return (
    <>
      <ul className={styles.gallery}>
        {images.map((image, index) => (
          <li key={index}>
            <figure className={styles.figure}>
              <button
                type="button"
                className={styles.galleryButton}
                aria-label={`Ampliar imagen ${index + 1} de ${images.length}: ${image.alt}`}
                onClick={() => setOpenIndex(index)}
              >
                <NewsImage
                  image={image}
                  sizes="(max-width: 520px) calc(100vw - 4.5rem), 330px"
                  className={styles.galleryImage}
                />
              </button>
              <NewsFigureCaption image={image} />
            </figure>
          </li>
        ))}
      </ul>
      {openIndex === null ? null : (
        <NewsGalleryDialog
          images={images}
          index={openIndex}
          onChange={setOpenIndex}
          onClose={() => setOpenIndex(null)}
        />
      )}
    </>
  );
};
