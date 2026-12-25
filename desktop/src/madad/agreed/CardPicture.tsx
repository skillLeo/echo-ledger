// The picture that goes with the message, as the other side will see it. When it could not be made, one line says that only the text goes.
import { useEffect, useState } from "react";
import { menuProps } from "../frame/menuText";
import { word, type WindowLang } from "../words";
import "../styles";
import "./agreed.css";

export function CardPicture({ picture, lang }: { picture: Blob | null; lang: WindowLang }) {
  const [address, setAddress] = useState<string>();
  useEffect(() => {
    if (!picture) return setAddress(undefined);
    const url = URL.createObjectURL(picture);
    setAddress(url);
    return () => URL.revokeObjectURL(url);
  }, [picture]);
  if (!picture) return <p className="mdg-quiet" role="status" {...menuProps(lang)}>{word("agreed.noPicture", lang)}</p>;
  return address ? <img className="mdg-picture" src={address} alt={word("agreed.picture", lang)} /> : null;
}
