import { useCallback, useLayoutEffect, useRef } from "react";
import { Link, useLocation } from "react-router-dom";
import "./MovieNavigation.css";

export function MovieNavigation({
  showLibrary = false,
}: {
  showLibrary?: boolean;
}) {
  const { pathname } = useLocation();
  const nav = useRef<HTMLElement>(null);
  const indicator = useRef<HTMLSpanElement>(null);

  const section = pathname === "/concierge" ? "concierge" : pathname === "/activity"
    ? "activity"
    : pathname === "/"
      ? "home"
      : pathname === "/for-you"
        ? "for-you"
        : pathname === "/cinemas"
          ? "cinemas"
          : pathname.startsWith("/library")
            ? "library"
            : pathname === "/collections" || pathname.startsWith("/collections/")
              ? "collections"
              : pathname === "/movie-nights" ||
                  pathname.startsWith("/movie-nights/")
                ? "movie-nights"
                : pathname.startsWith("/discover") ||
                    pathname.startsWith("/movies/")
                  ? "discover"
                  : null;
  const position = useCallback((snap = false) => {
    const bar = nav.current;
    const line = indicator.current;
    if (!bar || !line) return;

    const active = bar.querySelector<HTMLAnchorElement>(
      '[aria-current="page"]',
    );
    if (!active) {
      line.style.opacity = "0";
      return;
    }

    if (snap || line.style.transform === "") line.dataset.snap = "true";
    line.style.transform = `translateX(${active.offsetLeft}px) scaleX(${active.offsetWidth})`;
    line.style.opacity = "1";

    if (line.dataset.snap) {
      line.getBoundingClientRect();
      delete line.dataset.snap;
    }
  }, []);

  useLayoutEffect(() => position(), [section, position]);

  useLayoutEffect(() => {
    if (!nav.current) return;

    let initial = true;
    const observer = new ResizeObserver(() => {
      if (initial) {
        initial = false;
        return;
      }
      position(true);
    });

    observer.observe(nav.current);
    return () => observer.disconnect();
  }, [position]);

  return (
    <nav ref={nav} className="discovery-nav" aria-label="Movie navigation">
      <span ref={indicator} className="nav-indicator" aria-hidden="true" />

      <Link to="/" aria-current={section === "home" ? "page" : undefined}>
        Home
      </Link>

      <Link
        to="/discover"
        aria-current={section === "discover" ? "page" : undefined}
      >
        Discover
      </Link>

      <Link
        to="/collections"
        aria-current={section === "collections" ? "page" : undefined}
      >
        Collections
      </Link>

      {showLibrary && (
        <Link
          to="/activity"
          aria-current={section === "activity" ? "page" : undefined}
        >
          Activity
        </Link>
      )}

      {showLibrary && (
        <Link
          to="/for-you"
          aria-current={section === "for-you" ? "page" : undefined}
        >
          For You
        </Link>
      )}

      {showLibrary && (
        <Link to="/concierge" aria-current={section === "concierge" ? "page" : undefined}>
          AI Concierge
        </Link>
      )}

      {showLibrary && (
        <Link
          to="/cinemas"
          aria-current={section === "cinemas" ? "page" : undefined}
        >
          Cinemas
        </Link>
      )}

      {showLibrary && (
        <Link
          to="/library"
          aria-current={section === "library" ? "page" : undefined}
        >
          Library
        </Link>
      )}

      {showLibrary && (
        <Link
          to="/movie-nights"
          aria-current={section === "movie-nights" ? "page" : undefined}
        >
          Movie Nights
        </Link>
      )}
    </nav>
  );
}
