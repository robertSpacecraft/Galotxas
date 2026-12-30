import { Link } from 'react-router-dom';

const isExternal = (href) => /^https?:/i.test(href);
// Los archivos y los correos no son rutas de la aplicación: los resuelve el navegador.
const isFile = (href) => /\.[^/]+$/.test(href.split(/[?#]/, 1)[0]);

/** Recibe un destino ya validado por `normalizeNewsLink`. */
export const NewsLink = ({ href, className, children }) => {
  if (isExternal(href)) {
    return (
      <a className={className} href={href} target="_blank" rel="noopener noreferrer">{children}</a>
    );
  }
  if (!href.startsWith('/') || isFile(href)) {
    return <a className={className} href={href}>{children}</a>;
  }

  return <Link className={className} to={href}>{children}</Link>;
};
