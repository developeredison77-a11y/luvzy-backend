import { useEffect, useState } from 'react';

const fallbackImage = '/images/defaults/default-image.png';

type Props = {
    src: string | null;
    name: string;
    className: string;
    alt?: string;
};

export default function UserProfileAvatar({ src, name, className, alt = '' }: Props) {
    const [imageSource, setImageSource] = useState(src ?? fallbackImage);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        setImageSource(src ?? fallbackImage);
        setFailed(false);
    }, [src]);

    return <span className={`inline-grid shrink-0 place-items-center overflow-hidden bg-[#f1edff] ${className}`}>
        {failed
            ? <span aria-hidden="true" className="text-sm font-bold text-violet-800">{name.trim().slice(0, 1).toUpperCase() || '?'}</span>
            : <img src={imageSource} alt={alt} loading="lazy" decoding="async" className="size-full object-cover" onError={() => {
                if (imageSource !== fallbackImage) setImageSource(fallbackImage);
                else setFailed(true);
            }} />}
    </span>;
}
