import "./home.css";
import PendingOrdersNotice from "../components/home/PendingOrdersNotice";
import Hero from "../components/home/Hero";
import Events from "../components/home/Events";
import HowItWorks from "../components/home/HowItWorks";
import Modalities from "../components/home/Modalities";
import Guidance from "../components/home/Guidance";
import FAQ from "../components/home/FAQ";
import FinalCTA from "../components/home/FinalCTA";
export default function Home() {
  return (
    <div className="home">
      <PendingOrdersNotice />
      <Hero />
      <Events />
      <HowItWorks />
      <Modalities />
      <Guidance />
      <FAQ />
      <FinalCTA />
    </div>
  );
}
