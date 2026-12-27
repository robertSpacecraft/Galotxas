import { useId } from 'react';
import { Link } from 'react-router-dom';
import { presentClubUpdate } from './clubUpdatePresentation';
import styles from './NotificationItem.module.css';

export const ClubUpdateItem = ({ update, onNavigate }) => {
  const detailId = useId();
  const { title, detail, date, dateLabel, path } = presentClubUpdate(update);

  return (
    <li className={styles.item}>
      <h3 className={styles.title}>
        {path ? (
          <Link
            to={path}
            className={styles.link}
            aria-describedby={detail ? detailId : undefined}
            onClick={() => onNavigate(path)}
          >
            {title}
          </Link>
        ) : title}
      </h3>
      {detail ? <p id={detailId} className={styles.body}>{detail}</p> : null}
      {date ? (
        <p className={styles.time}>{dateLabel}: <time dateTime={date.value}>{date.text}</time></p>
      ) : null}
    </li>
  );
};
