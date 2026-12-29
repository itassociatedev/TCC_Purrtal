import useDisplayPreferences from './useDisplayPreferences';
import { useEffect, useMemo, useState } from 'react';
import GHImage from '@/Assets/GH.webp';
import ALBImage from '@/Assets/ALB.webp';
import GHPortraitImage from '@/Assets/GH Portrait.webp';
import ALBPortraitImage from '@/Assets/ALB Portrait.webp';
import MKTPortraitImage from '@/Assets/MKT Portrait 1.webp';
import MKTImage from '@/Assets/MKT.webp';

export default function BackgroundCarousel() {
    const [{compatibility}]=useDisplayPreferences();
    const [currentSlide, setCurrentSlide] = useState(0);
    const [isMobile, setIsMobile] = useState(() => window.matchMedia('(max-width: 639px)').matches);

    const desktopSlides = useMemo(() => ([
        { src: GHImage, position: 'center center' },
        { src: ALBImage, position: 'center center' },
        { src: MKTImage, position: 'center center' },
    ]), []);

    const mobileSlides = useMemo(() => ([
        { src: MKTPortraitImage, position: 'center center' },
        { src: ALBPortraitImage, position: 'center center' },
        { src: GHPortraitImage, position: 'center center' },
    ]), []);

    const slides = isMobile ? mobileSlides : desktopSlides;
    // A picture is downloaded only when its turn comes: together they are over 1 MB, on the first page everyone opens.
    const [seen, setSeen] = useState(() => new Set());
    const current = slides[currentSlide].src;
    if (!seen.has(current)) setSeen(new Set(seen).add(current));

    useEffect(() => {
        const mediaQuery = window.matchMedia('(max-width: 639px)');
        const updateViewport = (event) => {
            setIsMobile(event.matches);
        };

        setIsMobile(mediaQuery.matches);
        mediaQuery.addEventListener('change', updateViewport);

        return () => mediaQuery.removeEventListener('change', updateViewport);
    }, []);

    useEffect(() => {
        setCurrentSlide(0);
    }, [isMobile]);

    useEffect(() => {
        // Decode the next photograph before fading it in to avoid an unloaded frame.
        if(compatibility)return;
        let cancelled=false;
        const interval = setInterval(() => {
            const next=(currentSlide+1)%slides.length;
            const image=new Image();image.src=slides[next].src;
            image.decode().then(()=>{if(!cancelled)setCurrentSlide(next);}).catch(()=>{});
        }, 5000);

        return () => {cancelled=true;clearInterval(interval);};
    }, [slides,currentSlide,compatibility]);

    return (
        <>
            {slides.map((slide, index) => (
                <div
                    key={index}
                    className={`clinic-background-slide absolute inset-0 transition-opacity duration-1000 ${
                        index === currentSlide ? 'opacity-100' : 'opacity-0'
                    }`}
                >
                    {seen.has(slide.src) && <img
                        src={slide.src}
                        alt={`Slide ${index + 1}`}
                        decoding="async"
                        fetchPriority={index === 0 ? 'high' : 'low'}
                        className="w-full h-full object-cover"
                        style={{ objectPosition: slide.position }}
                    />}
                </div>
            ))}
        </>
    );
}
