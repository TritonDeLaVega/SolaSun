document.addEventListener('DOMContentLoaded', () => {
  const header = document.querySelector('.site-header');

  // Dégradé sans aucune couleur blanche ou trop claire
  // Transitions JAUNE ↔ TURQUOISE raccourcies et plus dynamiques
  const gradient = `
    linear-gradient(
      90deg,

      /* JAUNE — zone courte */
      #F5B700 0%,
      #FFD700 3%,
      #F5C700 6%,

      /* Transition douce vers turquoise */
      #D4C760 9%,
      #A8B870 12%,

      /* TURQUOISE — zone courte */
      #00A8A8 15%,
      #00B4B4 20%,
      #00C0C0 25%,
      #00CCCC 30%,
      #00D4D4 35%,

      /* Transition retour vers jaune */
      #00B4B4 40%,
      #00A8A8 45%,
      #A8B870 50%,
      #D4C760 55%,

      /* JAUNE — retour rapide */
      #FFD700 60%,
      #F5C700 65%,
      #F5B700 70%,

      /* Transition finale turquoise */
      #A8B870 75%,
      #00A8A8 80%,
      #00D4D4 90%,
      #F5B700 100%
    )
  `;

  header.style.backgroundImage = gradient;
  header.style.backgroundSize = '1400% 100%'; // transitions plus fines
  header.style.backgroundRepeat = 'repeat-x';

  let x = 0;

  function animate() {
    x -= 0.12; // vitesse réduite (plus lent, plus smooth)
    if (x <= -100) x = 0;

    header.style.backgroundPosition = `${x}% 0`;

    requestAnimationFrame(animate);
  }

  animate();
});
