import { useLayoutEffect, useRef } from 'react';
import { NewsFigureCaption } from './NewsFigureCaption';
import { NewsImage } from './NewsImage';
import styles from './NewsGalleryDialog.module.css';

/** El elemento nativo aporta el foco contenido, Escape y la devolución del foco a la miniatura. */
export const NewsGalleryDialog = ({ images, index, onChange, onClose }) => {
  const dialogRef = useRef(null);
  const image = images[index];
  const hasSeveral = images.length > 1;

  useLayoutEffect(() => {
    const dialog = dialogRef.current;
    dialog.showModal();

    return () => dialog.close();
  }, []);

  const move = (offset) => onChange((index + offset + images.length) % images.length);

  const handleKeyDown = (event) => {
    if (!hasSeveral || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    move(event.key === 'ArrowLeft' ? -1 : 1);
  };

  const handleClose = () => {
    if (!dialogRef.current?.open) onClose();
  };

  return (
    <dialog
      ref={dialogRef}
      className={styles.dialog}
      aria-label="Imagen ampliada"
      onKeyDown={handleKeyDown}
      onClick={(event) => event.target === event.currentTarget && onClose()}
      onClose={handleClose}
    >
      <div className={styles.content}>
        <div className={styles.actions}>
          <button type="button" onClick={onClose}>Cerrar</button>
          {hasSeveral ? (
            <>
              <button type="button" onClick={() => move(-1)}>Anterior</button>
              <button type="button" onClick={() => move(1)}>Siguiente</button>
              <span role="status">{`${index + 1} de ${images.length}`}</span>
            </>
          ) : null}
        </div>
        <figure className={styles.figure}>
          <NewsImage key={index} image={image} sizes="100vw" eager className={styles.image} />
          <NewsFigureCaption image={image} />
        </figure>
      </div>
    </dialog>
  );
};
